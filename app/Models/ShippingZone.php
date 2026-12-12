<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class ShippingZone extends Model
{
    protected $fillable = [
        'province', 'municipality', 'locality', 'shipping_amount', 'currency', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'shipping_amount' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $zone): void {
            $zone->currency = strtoupper((string) $zone->currency);
            if (! in_array($zone->currency, ['CUP', 'USD'], true)) {
                throw ValidationException::withMessages(['currency' => 'Las tarifas de envío solo pueden usar CUP o USD.']);
            }
        });
    }

    public function label(): string
    {
        return implode(' · ', array_filter([$this->locality, $this->municipality, $this->province]));
    }
}
