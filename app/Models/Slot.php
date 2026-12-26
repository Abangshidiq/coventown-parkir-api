<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Slot extends Model
{
    protected $fillable = [
        'code',
        'status',
    ];

    public function reservation()
    {
        return $this->hasOne(Reservation::class);
    }

    public function logs()
    {
        return $this->hasMany(SlotLog::class);
    }

    /**
     * 'occupied' (biru), 'booked' (merah), atau 'empty' (abu-abu).
     */
    public function displayStatus(): string
    {
        if ($this->status === 'occupied') {
            return 'occupied';
        }

        return $this->reservation ? 'booked' : 'empty';
    }

    /**
     * Box merah selalu terkunci untuk satpam.
     */
    public function isLocked(): bool
    {
        return $this->status === 'empty'
            && $this->reservation !== null;
    }
}