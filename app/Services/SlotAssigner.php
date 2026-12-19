<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\Slot;
use App\Models\SlotLog;
use Illuminate\Support\Facades\DB;

class SlotAssigner
{
    /**
     * Pilihkan box untuk semua reservasi yang sudah masuk jendela waktu dan belum punya box.
     * Reservasi dengan jam datang paling awal dilayani lebih dulu.
     * Berhenti kalau box kosong habis atau tidak ada lagi reservasi yang menunggu.
     *
     * @return int jumlah reservasi yang baru mendapat box
     */
    public function assignPending(): int
    {
        // Lepaskan dulu reservasi yang sudah lewat batas tunggu, supaya box-nya bisa dipakai lagi
        $this->releaseExpired();

        // Pemeriksaan murah dulu: kalau tidak ada yang menunggu, tidak perlu mengunci apa pun
        if (! $this->adaYangMenunggu()) {
            return 0;
        }

        $assigned = 0;

        // Batas 100 putaran sebagai pengaman agar tidak pernah berputar tanpa henti
        for ($i = 0; $i < 100; $i++) {
            if (! $this->assignNext()) {
                break;
            }

            $assigned++;
        }

        return $assigned;
    }

    /**
     * Sama seperti assignPending, tapi tidak pernah melempar error:
     * kegagalan hanya dicatat di log, sehingga permintaan yang memanggilnya tetap berhasil.
     */
    public function assignPendingSafely(): int
    {
        try {
            return $this->assignPending();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * Hapus reservasi yang jam datangnya sudah lewat batas tunggu (default 40 menit).
     * Box yang dipegangnya otomatis kembali abu-abu dan dicatat di riwayat.
     *
     * @return int jumlah reservasi yang dilepas
     */
    public function releaseExpired(): int
    {
        // Pemeriksaan murah dulu: kalau tidak ada yang kedaluwarsa, tidak perlu mengunci apa pun
        if (! Reservation::where('arrival_time', '<=', $this->batasKedaluwarsa())->exists()) {
            return 0;
        }

        $released = 0;

        // Batas 100 putaran sebagai pengaman agar tidak pernah berputar tanpa henti
        for ($i = 0; $i < 100; $i++) {
            $result = $this->releaseNext();

            if ($result === null) {
                break;
            }

            if ($result) {
                $released++;
            }
        }

        return $released;
    }

    /**
     * Reservasi dengan jam datang sebelum batas ini sudah melewati waktu tunggu.
     */
    private function batasKedaluwarsa(): \Illuminate\Support\Carbon
    {
        return now()->subMinutes((int) config('parking.grace_minutes'));
    }

    /**
     * Lepaskan satu reservasi yang kedaluwarsa.
     * Mengembalikan true (dilepas), false (dilewati karena datanya baru berubah),
     * atau null (tidak ada lagi yang kedaluwarsa).
     */
    private function releaseNext(): ?bool
    {
        $limit = $this->batasKedaluwarsa();

        return DB::transaction(function () use ($limit) {
            $candidate = Reservation::where('arrival_time', '<=', $limit)
                ->orderBy('arrival_time')
                ->orderBy('id')
                ->first();

            if (! $candidate) {
                return null;
            }

            // Urutan kunci sama dengan satpam dan admin: box dulu, reservasi kemudian
            if ($candidate->slot_id) {
                Slot::whereKey($candidate->slot_id)->lockForUpdate()->first();
            }

            $reservation = Reservation::lockForUpdate()->find($candidate->id);

            // Datanya baru berubah (dihapus satpam atau admin, jadwal diubah, atau box baru dipilih)
            if (
                ! $reservation
                || $reservation->slot_id != $candidate->slot_id
                || $reservation->arrival_time->gt($limit)
            ) {
                return false;
            }

            if ($reservation->slot_id) {
                $menit = (int) config('parking.grace_minutes');

                SlotLog::create([
                    'slot_id'     => $reservation->slot_id,
                    'user_id'     => null, // dikerjakan sistem
                    'from_status' => 'booked',
                    'to_status'   => 'empty',
                    'note'        => "Reservasi {$reservation->customer_name} ({$reservation->plate}) "
                        . "tidak datang dalam {$menit} menit, box dikosongkan",
                ]);
            }

            $reservation->delete();

            return true;
        }, 3);
    }

    /**
     * Batas waktu jendela: reservasi dengan jam datang sebelum batas ini sudah boleh dapat box.
     */
    private function batasJendela(): \Illuminate\Support\Carbon
    {
        return now()->addHours((int) config('parking.assign_hours_before'));
    }

    private function adaYangMenunggu(): bool
    {
        return Reservation::whereNull('slot_id')
            ->where('arrival_time', '<=', $this->batasJendela())
            ->exists();
    }

    /**
     * Pilihkan satu box untuk satu reservasi. Mengembalikan false kalau tidak ada yang bisa dikerjakan.
     */
    private function assignNext(): bool
    {
        $limit = $this->batasJendela();

        return DB::transaction(function () use ($limit) {
            // Box kosong yang belum dipegang reservasi, kode terkecil lebih dulu (P01, P02, ...)
            $slot = Slot::where('status', 'empty')
                ->whereDoesntHave('reservation')
                ->orderBy('code')
                ->lockForUpdate()
                ->first();

            if (! $slot) {
                return false;
            }

            // Reservasi yang menunggu dan jamnya sudah masuk jendela, jam datang paling awal dulu
            $reservation = Reservation::whereNull('slot_id')
                ->where('arrival_time', '<=', $limit)
                ->orderBy('arrival_time')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $reservation) {
                return false;
            }

            $reservation->update(['slot_id' => $slot->id]);

            SlotLog::create([
                'slot_id'     => $slot->id,
                'user_id'     => null, // dikerjakan sistem
                'from_status' => 'empty',
                'to_status'   => 'booked',
                'note'        => "Dipilih otomatis untuk reservasi {$reservation->customer_name} ({$reservation->plate})",
            ]);

            return true;
        }, 3);
    }
}