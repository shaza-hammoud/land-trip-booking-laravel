<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Trip extends Model
{
    protected $fillable = [
        'route_code',
        'origin',
        'destination',
        'departure_at',
        'total_seats',
        'fare_usd',
        'status',
    ];

    protected $casts = [
        'departure_at' => 'datetime',
        'total_seats' => 'integer',
        'fare_usd' => 'decimal:2',
    ];

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function evaluations(): HasMany
    {
        return $this->hasMany(Evaluation::class);
    }
}
