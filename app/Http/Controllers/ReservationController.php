<?php

namespace App\Http\Controllers;

use App\Events\ParkingChanged;
use App\Models\Reservation;
use App\Models\Slot;
use App\Models\SlotLog;
use App\Services\SlotAssigner;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReservationController extends Controller
{
    public function __construct(private SlotAssigner $assigner)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = Reservation::with(['slot', 'preferredSlot', 'creator'])->orderBy('arrival_time');

        if ($request->filled('date')) {
            $day = Carbon::createFromFormat('Y-m-d', $request->input('date'), config('app.timezone'));
            $query->whereBetween('arrival_time', [$day->copy()->startOfDay(), $day->copy()->endOfDay()]);
        } else {
            $query->where(fn ($q) => $q
                ->where('arrival_time', '>=', now()->startOfDay())
                ->orWhereIn('status', [Reservation::MENUNGGU, Reservation::TELAT]));
        }

        return response()->json(
            $query->get()->map(fn (Reservation $r) => $this->reservationData($r))
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizePlate($request);

        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:100'],
            'plate'         => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9 ]+$/'],
            'vehicle_type'  => ['required', Rule::in(['mobil', 'motor'])],
            'arrival_time'  => ['required', 'date'],
            'slot_code'     => ['nullable', 'string'],
        ]);

        $arrival = $this->parseArrival($data['arrival_time']);
        $this->ensureFuture($arrival);

        $preferredId = null; // kosong = otomatis

        if (! empty($data['slot_code'])) {
            if ($data['vehicle_type'] !== 'mobil') {
                $this->rejectSlot('Motor tidak memakai box parkir.');
            }
            $preferredId = $this->findSlotId($data['slot_code']);
        }

        $reservation = Reservation::create([
            'customer_name'     => $data['customer_name'],
            'plate'             => $data['plate'],
            'vehicle_type'      => $data['vehicle_type'],
            'arrival_time'      => $arrival,
            'preferred_slot_id' => $preferredId,
            'created_by'        => $request->user()->id,
        ]);

        $this->assigner->syncSafely();

        ParkingChanged::notify();

        return response()->json(
            $this->reservationData($reservation->refresh()->load(['slot', 'creator'])),
            201
        );
    }

    public function update(Request $request, Reservation $reservation): JsonResponse
    {
        $this->normalizePlate($request);

        $data = $request->validate([
            'customer_name' => ['sometimes', 'string', 'max:100'],
            'plate'         => ['sometimes', 'string', 'max:20', 'regex:/^[A-Z0-9 ]+$/'],
            'vehicle_type'  => ['sometimes', Rule::in(['mobil', 'motor'])],
            'arrival_time'  => ['sometimes', 'date'],
            'slot_code'     => ['nullable', 'string'],
        ]);

        $userId = $request->user()->id;

        $result = DB::transaction(function () use ($data, $reservation, $userId) {
            $reservation = $this->lockReservation($reservation);
            $this->ensureStatus($reservation, [Reservation::MENUNGGU], 'diedit');

            if (isset($data['customer_name'])) {
                $reservation->customer_name = $data['customer_name'];
            }
            if (isset($data['plate'])) {
                $reservation->plate = $data['plate'];
            }

            if (isset($data['arrival_time'])) {
                $arrival = $this->parseArrival($data['arrival_time']);

                if (! $arrival->equalTo($reservation->arrival_time)) {
                    $this->ensureFuture($arrival);
                    $reservation->arrival_time = $arrival;
                    $this->releaseSlot($reservation, $userId, 'diubah jadwalnya, box dilepas');
                }
            }

            if (isset($data['vehicle_type'])) {
                $reservation->vehicle_type = $data['vehicle_type'];

                if ($data['vehicle_type'] === 'motor') {
                    $this->releaseSlot($reservation, $userId, 'diubah jadi motor, box dilepas');
                    $reservation->preferred_slot_id = null;
                }
            }

            // slot_code dikirim: kode = manual, null = kembali otomatis
            if (array_key_exists('slot_code', $data)) {
                $this->setPreference($reservation, $data['slot_code'], $userId);
            }

            $reservation->save();

            return $reservation;
        }, 3);

        $this->assigner->syncSafely();

        ParkingChanged::notify();

        return response()->json($this->reservationData($result->refresh()->load(['slot', 'creator'])));
    }

    public function arrive(Request $request, Reservation $reservation): JsonResponse
    {
        $userId = $request->user()->id;

        $result = DB::transaction(function () use ($reservation, $userId) {
            $reservation = $this->lockReservation($reservation);
            $this->ensureStatus($reservation, [Reservation::MENUNGGU, Reservation::TELAT], 'ditandai tiba');

            if ($reservation->status === Reservation::TELAT) {
                $reservation->update(['status' => Reservation::TIBA_TERLAMBAT]);

                return $reservation;
            }

            if ($reservation->vehicle_type === 'mobil') {
                if (! $reservation->slot_id) {
                    abort(409, 'Belum ada slot untuk reservasi ini.');
                }

                $slot = $reservation->slot;
                $slot->update(['status' => 'occupied']);

                SlotLog::create([
                    'slot_id'     => $slot->id,
                    'user_id'     => $userId,
                    'from_status' => 'booked',
                    'to_status'   => 'occupied',
                    'note'        => "Reservasi {$this->label($reservation)} tiba",
                ]);

                $reservation->parked_slot_code = $slot->code;
                $reservation->slot_id = null;
            }

            $reservation->status = Reservation::TIBA;
            $reservation->save();

            return $reservation;
        }, 3);

        ParkingChanged::notify();

        return response()->json($this->reservationData($result->refresh()->load(['slot', 'creator'])));
    }

    public function destroy(Request $request, Reservation $reservation): JsonResponse
    {
        $userId = $request->user()->id;

        DB::transaction(function () use ($reservation, $userId) {
            $reservation = $this->lockReservation($reservation);
            $this->ensureStatus($reservation, [Reservation::MENUNGGU, Reservation::TELAT], 'dibatalkan');

            $this->releaseSlot($reservation, $userId, 'dibatalkan admin');
            $reservation->status = Reservation::BATAL;
            $reservation->save();
        }, 3);

        $this->assigner->syncSafely();

        ParkingChanged::notify();

        return response()->json(['message' => 'Reservasi dibatalkan.']);
    }

    /**
     * Simpan box pilihan admin. Box dipasang oleh SlotAssigner saat waktunya.
     */
    private function setPreference(Reservation $reservation, ?string $code, int $userId): void
    {
        if (! $code) {
            $reservation->preferred_slot_id = null;

            return;
        }

        if ($reservation->vehicle_type !== 'mobil') {
            $this->rejectSlot('Motor tidak memakai box parkir.');
        }

        $slotId = $this->findSlotId($code);

        if ($reservation->preferred_slot_id === $slotId) {
            return;
        }

        $reservation->preferred_slot_id = $slotId;

        if ($reservation->slot_id !== $slotId) {
            $this->releaseSlot($reservation, $userId, 'ganti box pilihan');
        }
    }

    private function findSlotId(string $code): int
    {
        $id = Slot::where('code', strtoupper($code))->value('id');

        if (! $id) {
            $this->rejectSlot('Box tidak ditemukan.');
        }

        return $id;
    }

    private function rejectSlot(string $message): never
    {
        throw ValidationException::withMessages(['slot_code' => [$message]]);
    }

    private function releaseSlot(Reservation $reservation, int $userId, string $reason): void
    {
        if (! $reservation->slot_id) {
            return;
        }

        SlotLog::create([
            'slot_id'     => $reservation->slot_id,
            'user_id'     => $userId,
            'from_status' => 'booked',
            'to_status'   => 'empty',
            'note'        => "Reservasi {$this->label($reservation)} {$reason}",
        ]);

        $reservation->slot_id = null;
    }

    private function ensureStatus(Reservation $reservation, array $allowed, string $action): void
    {
        if (! in_array($reservation->status, $allowed, true)) {
            abort(409, "Reservasi berstatus {$reservation->status} tidak bisa {$action}.");
        }
    }

    private function lockReservation(Reservation $bound): Reservation
    {
        $slotId = Reservation::whereKey($bound->id)->value('slot_id');

        if ($slotId) {
            Slot::whereKey($slotId)->lockForUpdate()->first();
        }

        $locked = Reservation::lockForUpdate()->findOrFail($bound->id);

        if ($locked->slot_id != $slotId) {
            abort(409, 'Data reservasi baru saja berubah, silakan coba lagi.');
        }

        return $locked;
    }

    private function normalizePlate(Request $request): void
    {
        if (is_string($request->input('plate'))) {
            $plate = strtoupper(preg_replace('/\s+/', ' ', trim($request->input('plate'))));
            $request->merge(['plate' => $plate]);
        }
    }

    private function parseArrival(string $value): Carbon
    {
        return Carbon::parse($value, config('app.timezone'))->setTimezone(config('app.timezone'));
    }

    private function ensureFuture(Carbon $arrival): void
    {
        if ($arrival->lte(now())) {
            throw ValidationException::withMessages([
                'arrival_time' => ['Jam datang harus di masa depan.'],
            ]);
        }
    }

    private function label(Reservation $reservation): string
    {
        return "{$reservation->customer_name} ({$reservation->plate})";
    }

    private function reservationData(Reservation $r): array
    {
        return [
            'id'                  => $r->id,
            'customer_name'       => $r->customer_name,
            'plate'               => $r->plate,
            'vehicle_type'        => $r->vehicle_type,
            'arrival_time'        => $r->arrival_time->toIso8601String(),
            'status'              => $r->status,
            'slot_code'           => $r->slot?->code ?? $r->parked_slot_code,
            'preferred_slot_code' => $r->preferredSlot?->code,
            'created_by'          => $r->creator?->username,
        ];
    }
}