<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('motor_slots', function (Blueprint $table) {
            $table->id();
            $table->string('code', 10)->unique();
            $table->unsignedSmallInteger('capacity')->default(15);
            $table->unsignedSmallInteger('occupied_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('motor_slots');
    }
};