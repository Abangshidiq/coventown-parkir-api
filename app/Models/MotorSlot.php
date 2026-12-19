<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MotorSlot extends Model
{
    protected $fillable = [
        'code',
        'capacity',
        'occupied_count',
    ];

    protected function casts(): array
    {
        return [
            'capacity'       => 'integer',
            'occupied_count' => 'integer',
        ];
    }
}