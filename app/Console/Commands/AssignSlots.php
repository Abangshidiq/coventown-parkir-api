<?php

namespace App\Console\Commands;

use App\Events\ParkingChanged;
use App\Services\SlotAssigner;
use Illuminate\Console\Command;

class AssignSlots extends Command
{
    protected $signature = 'parking:assign-slots';

    protected $description = 'Perbarui status reservasi dan pilihkan box otomatis';

    public function handle(SlotAssigner $assigner): int
    {
        $count = $assigner->sync();

        if ($count > 0) {
            ParkingChanged::notify();
        }

        $this->info("{$count} reservasi diperbarui.");

        return self::SUCCESS;
    }
}