<?php

namespace Database\Seeders;

use App\Models\MotorSlot;
use Illuminate\Database\Seeder;

class MotorSlotSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['M01', 'M02'] as $code) {
            MotorSlot::firstOrCreate(
                ['code' => $code],
                ['capacity' => 15, 'occupied_count' => 0]
            );
        }
    }
}