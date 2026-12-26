<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->enum('vehicle_type', ['mobil', 'motor'])->default('mobil')->after('plate');
            $table->enum('status', ['menunggu', 'tiba', 'tiba_terlambat', 'telat', 'batal'])
                ->default('menunggu')->after('arrival_time')->index();
            $table->string('parked_slot_code', 10)->nullable()->after('slot_id');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn(['vehicle_type', 'status', 'parked_slot_code']);
        });
    }
};