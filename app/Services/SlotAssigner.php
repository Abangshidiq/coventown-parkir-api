<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\Slot;
use App\Models\SlotLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SlotAssigner
{
    public function sync(): int
    {
        return $this->markLate() + $this->cancelStale() + $this->assignPending();
    }

    public function syncSafely(): int
    {
        try {
            return $this->sync();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    private function markLate(): int
    {
        $limit = now()->subMinutes((int) config('parking.late_after_minutes'));

        $ids = Reservation::where('status', Reservation::MENUNGGU)
            ->where('arrival_time', '<=', $limit)
            ->pluck('id');

        $changed = 0;

        foreach ($ids as $id) {
            $changed += DB::transaction(function () use ($id, $limit) {
                $slotId = Reservation::whereKey($id)->value('slot_id');
                if ($slotId) {
                    Slot::whereKey($slotId)->lockForUpdate()->first();
                }

                $reservation = Reservation::lockForUpdate()->find($id);

                if (! $reservation
                    || $reservation->status !== Reservation::MENUNGGU
                    || $reservation->arrival_time->gt($limit)
                    || $reservation->slot_id != $slotId) {
                    return 0;
                }

                if ($slotId) {
                    SlotLog::create([
                        'slot_id'     => $slotId,
                        'user_id'     => null,
                        'from_status' => 'booked',
                        'to_status'   => 'empty',
                        'note'        => "Reservasi {$reservation->customer_name} ({$reservation->plate}) telat, box dikosongkan",
                    ]);
                }

                $reservation->update(['status' => Reservation::TELAT, 'slot_id' => null]);

                return 1;
            }, 3);
        }

        return $changed;
    }

    private function cancelStale(): int
    {
        return Reservation::where('status', Reservation::TELAT)
            ->where('arrival_time', '<', now()->startOfDay())
            ->where('arrival_time', '<=', now()->subHours((int) config('parking.cancel_after_hours')))
            ->update(['status' => Reservation::BATAL]);
    }

    public function assignPending(): int
    {
        if (! $this->antrian($this->batasJendela())->exists()) {
            return 0;
        }

        $assigned = 0;

        for ($i = 0; $i < 100; $i++) {
            if (! $this->assignNext()) {
                break;
            }

            $assigned++;
        }

        return $assigned;
    }

    private function batasJendela(): Carbon
    {
        return now()->addHours((int) config('parking.assign_hours_before'));
    }

    private function antrian(Carbon $limit): Builder
    {
        return Reservation::where('status', Reservation::MENUNGGU)
            ->where('vehicle_type', 'mobil')
            ->whereNull('slot_id')
            ->where('arrival_time', '<=', $limit);
    }

    private function assignNext(): bool
    {
        $limit    = $this->batasJendela();
        $fallback = now()->addHours((int) config('parking.manual_fallback_hours_before'));

        return DB::transaction(function () use ($limit, $fallback) {
            // Urutan kunci: box dulu, baru reservasi
            $slots = Slot::orderBy('code')->lockForUpdate()->get();
            $queue = $this->antrian($limit)
                ->orderBy('arrival_time')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $held = Reservation::whereNotNull('slot_id')->pluck('slot_id');
            $free = $slots->where('status', 'empty')->whereNotIn('id', $held);

            // Box yang ditunggu pilihan manual tidak boleh diambil yang lain
            $reserved = $queue
                ->filter(fn (Reservation $r) => $r->preferred_slot_id && $r->arrival_time->gt($fallback))
                ->pluck('preferred_slot_id');

            foreach ($queue as $reservation) {
                $slot   = $free->firstWhere('id', $reservation->preferred_slot_id);
                $manual = $slot !== null;

                if (! $slot) {
                    // Masih lebih dari 1 jam: tetap tunggu box pilihan
                    if ($reservation->preferred_slot_id && $reservation->arrival_time->gt($fallback)) {
                        continue;
                    }

                    $slot = $free->whereNotIn('id', $reserved)->first();
                }

                if (! $slot) {
                    continue;
                }

                $reservation->update(['slot_id' => $slot->id]);

                SlotLog::create([
                    'slot_id'     => $slot->id,
                    'user_id'     => null,
                    'from_status' => 'empty',
                    'to_status'   => 'booked',
                    'note'        => ($manual ? 'Box pilihan admin' : 'Dipilih otomatis')
                        ." untuk reservasi {$reservation->customer_name} ({$reservation->plate})",
                ]);

                return true;
            }

            return false;
        }, 3);
    }
}