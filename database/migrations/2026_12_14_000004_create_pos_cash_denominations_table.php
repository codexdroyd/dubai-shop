<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_cash_denominations', function (Blueprint $table): void {
            $table->id();
            $table->string('currency', 3);
            $table->string('type', 10);
            $table->decimal('value', 12, 2);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['currency', 'type', 'value']);
            $table->index(['currency', 'is_active', 'sort_order']);
        });

        $now = now();
        $defaults = [
            'CUP' => ['bills' => [1000, 500, 200, 100, 50, 20, 10, 5, 3, 1], 'coins' => [3, 1, 0.20, 0.05, 0.02, 0.01]],
            'USD' => ['bills' => [100, 50, 20, 10, 5, 2, 1], 'coins' => [1, 0.50, 0.25, 0.10, 0.05, 0.01]],
        ];
        $rows = [];
        foreach ($defaults as $currency => $groups) {
            foreach ($groups as $type => $values) {
                foreach ($values as $index => $value) {
                    $rows[] = ['currency' => $currency, 'type' => $type, 'value' => number_format($value, 2, '.', ''), 'is_active' => true, 'sort_order' => $index, 'created_at' => $now, 'updated_at' => $now];
                }
            }
        }
        DB::table('pos_cash_denominations')->insert($rows);
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_cash_denominations');
    }
};
