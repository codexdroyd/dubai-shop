<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductPriceHistory extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'product_id', 'product_variant_id', 'product_name', 'variant_name', 'sku',
        'previous_price_amount', 'new_price_amount', 'previous_currency', 'currency',
        'changed_by', 'reason', 'effective_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_price_amount' => 'integer',
            'new_price_amount' => 'integer',
            'effective_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    public static function record(
        Product $product,
        ?ProductVariant $variant,
        ?int $previousAmount,
        ?string $previousCurrency,
        int $newAmount,
        string $currency,
    ): self {
        return static::query()->create([
            'product_id' => $product->id,
            'product_variant_id' => $variant?->id,
            'product_name' => $product->name,
            'variant_name' => $variant?->name,
            'sku' => $variant?->sku ?: $product->sku,
            'previous_price_amount' => $previousAmount,
            'new_price_amount' => $newAmount,
            'previous_currency' => $previousCurrency,
            'currency' => $currency,
            'changed_by' => auth()->id(),
            'effective_at' => now(),
        ]);
    }
}
