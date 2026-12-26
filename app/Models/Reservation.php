<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    public const MENUNGGU = 'menunggu';
    public const TIBA = 'tiba';
    public const TIBA_TERLAMBAT = 'tiba_terlambat';
    public const TELAT = 'telat';
    public const BATAL = 'batal';

    protected $fillable = [
        'customer_name',
        'plate',
        'vehicle_type',
        'arrival_time',
        'status',
        'slot_id',
        'preferred_slot_id',
        'parked_slot_code',
        'created_by',
    ];

    protected $attributes = [
        'status' => self::MENUNGGU,
    ];

    protected function casts(): array
    {
        return [
            'arrival_time'      => 'datetime',
            'slot_id'           => 'integer',
            'preferred_slot_id' => 'integer',
        ];
    }

    public function slot()
    {
        return $this->belongsTo(Slot::class);
    }

    public function preferredSlot()
    {
        return $this->belongsTo(Slot::class, 'preferred_slot_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}