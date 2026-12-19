<?php

namespace App\Http\Controllers;

use App\Events\ParkingChanged;
use App\Models\MotorSlot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MotorSlotController extends Controller
{
    /**
     * Daftar box motor untuk customer (tanpa login): kode, jumlah, kapasitas.
     */
    public function publicIndex(): JsonResponse
    {
        $slots = MotorSlot::orderBy('code')->get()
            ->map(fn (MotorSlot $slot) => $this->slotData($slot, false));

        return response()->json($slots);
    }

    /**
     * Daftar box motor untuk admin dan satpam (ikut menyertakan id).
     */
    public function index(): JsonResponse
    {
        $slots = MotorSlot::orderBy('code')->get()
            ->map(fn (MotorSlot $slot) => $this->slotData($slot, true));

        return response()->json($slots);
    }

    /**
     * Satpam menambah (+1) atau mengurangi (-1) jumlah motor di satu box.
     */
    public function updateCount(Request $request, MotorSlot $motorSlot): JsonResponse
    {
        $data = $request->validate([
            'delta' => ['required', 'integer', Rule::in([1, -1])],
        ]);

        $result = DB::transaction(function () use ($motorSlot, $data) {
            // Kunci baris supaya dua satpam yang menekan bersamaan tidak saling menimpa
            $slot = MotorSlot::lockForUpdate()->findOrFail($motorSlot->id);

            $new = $slot->occupied_count + (int) $data['delta'];

            if ($new > $slot->capacity) {
                return [
                    'changed'  => false,
                    'response' => response()->json(['message' => 'Box motor sudah penuh.'], 409),
                ];
            }

            if ($new < 0) {
                return [
                    'changed'  => false,
                    'response' => response()->json(['message' => 'Box motor sudah kosong.'], 409),
                ];
            }

            $slot->update(['occupied_count' => $new]);

            return [
                'changed'  => true,
                'response' => response()->json($this->slotData($slot->refresh(), true)),
            ];
        });

        if ($result['changed']) {
            ParkingChanged::notify();
        }

        return $result['response'];
    }

    /**
     * Bentuk data box motor yang dikirim ke frontend.
     */
    private function slotData(MotorSlot $slot, bool $withId): array
    {
        $data = [
            'code'     => $slot->code,
            'count'    => $slot->occupied_count,
            'capacity' => $slot->capacity,
            'label'    => "{$slot->occupied_count}/{$slot->capacity}", // contoh: 8/15
        ];

        return $withId ? ['id' => $slot->id] + $data : $data;
    }
}