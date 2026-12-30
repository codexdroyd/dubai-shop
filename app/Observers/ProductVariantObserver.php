<?php

namespace App\Observers;

use App\Models\ProductVariant;
use App\Models\ProductPriceHistory;
use App\Services\IntegrationEventPublisher;

class ProductVariantObserver
{
    public function __construct(private readonly IntegrationEventPublisher $publisher) {}

    public function created(ProductVariant $variant): void
    {
        $product = $variant->product()->first();

        if (! $product) {
            return;
        }

        $effectiveAmount = $variant->price_amount === null ? (int) $product->price_amount : (int) $variant->price_amount;
        ProductPriceHistory::record($product, $variant, null, null, $effectiveAmount, (string) $product->currency);
    }

    public function updated(ProductVariant $variant): void
    {
        if (! $variant->wasChanged('price_amount')) {
            return;
        }

        $product = $variant->product()->first();

        if (! $product) {
            return;
        }

        $previousAmount = $variant->getOriginal('price_amount');
        $currentAmount = $variant->price_amount;
        $previousEffective = $previousAmount === null ? (int) $product->price_amount : (int) $previousAmount;
        $currentEffective = $currentAmount === null ? (int) $product->price_amount : (int) $currentAmount;

        if ($previousEffective === $currentEffective) {
            return;
        }

        ProductPriceHistory::record(
            $product,
            $variant,
            $previousEffective,
            (string) $product->currency,
            $currentEffective,
            (string) $product->currency,
        );

        $this->publisher->publish(
            'price.changed',
            'catalog_item',
            $variant->external_id,
            max(1, (int) $product->external_revision),
            [
                'previous_price' => ['amount_minor' => $previousEffective, 'currency' => $product->currency],
                'current_price' => ['amount_minor' => $currentEffective, 'currency' => $product->currency],
            ],
        );
    }
}
