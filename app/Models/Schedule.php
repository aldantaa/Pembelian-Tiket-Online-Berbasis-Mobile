<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Schedule extends Model
{
    protected $fillable = [
        'bus_id',
        'nama_bus',
        'kota_asal',
        'kota_tujuan',
        'waktu_keberangkatan',
        'waktu_tiba',
        'harga',
        'kapasitas',
        'kursi_tersedia',
        'fasilitas',
    ];

    public function bus(): BelongsTo
    {
        return $this->belongsTo(Bus::class);
    }

    protected function casts(): array
    {
        return [
            'waktu_keberangkatan' => 'datetime',
            'waktu_tiba' => 'datetime',
            'harga' => 'integer',
            'kapasitas' => 'integer',
            'kursi_tersedia' => 'integer',
        ];
    }

    public function seats(): HasMany
    {
        return $this->hasMany(Seat::class);
    }

    public function getTotalSeatsAttribute(): int
    {
        return $this->seats()->count();
    }

    public function getAvailableSeatsAttribute(): int
    {
        return $this->seats()
            ->where('is_booked', false)
            ->count();
    }
}
