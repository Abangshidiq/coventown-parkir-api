<?php

namespace App\Http\Controllers;

use App\Events\ParkingChanged;
use App\Models\Slot;
use App\Models\SlotLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SlotController extends Controller
{
    public function index(): JsonResponse
    {
        $slots = Slot::with('reservation')->orderBy('code')->get()
            ->map(fn (Slot $slot) => $this->slotData($slot));

        return response()->json($slots);
    }

    public function updateStatus(Request $request, Slot $slot): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['empty', 'occupied'])],
        ]);

        $target = $data['status'];
        $user   = $request->user();

        $result = DB::transaction(function () use ($slot, $target, $user) {
            $slot = Slot::with('reservation')->lockForUpdate()->findOrFail($slot->id);

            $current = $slot->displayStatus();

            if ($slot->isLocked()) {
                return [
                    'changed'  => false,
                    'response' => response()->json([
                        'message' => 'Box ini sedang dipesan. Hanya admin yang bisa mengubahnya.',
                    ], 409),
                ];
            }

            if ($current === $target) {
                return [
                    'changed'  => false,
                    'response' => response()->json($this->slotData($slot)),
                ];
            }

            $slot->update(['status' => $target]);

            SlotLog::create([
                'slot_id'     => $slot->id,
                'user_id'     => $user->id,
                'from_status' => $current,
                'to_status'   => $target,
            ]);

            $slot->refresh();

            return [
                'changed'  => true,
                'response' => response()->json($this->slotData($slot)),
            ];
        });

        if ($result['changed']) {
            ParkingChanged::notify();
        }

        return $result['response'];
    }

    private function slotData(Slot $slot): array
    {
        $reservation = $slot->reservation;

        return [
            'id'          => $slot->id,
            'code'        => $slot->code,
            'status'      => $slot->displayStatus(),
            'locked'      => $slot->isLocked(),
            'reservation' => $reservation ? [
                'customer_name' => $reservation->customer_name,
                'plate'         => $reservation->plate,
                'arrival_time'  => $reservation->arrival_time->toIso8601String(),
            ] : null,
        ];
    }
}