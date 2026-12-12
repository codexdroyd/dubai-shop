<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_cash_sessions', function (Blueprint $table): void {
            $table->json('expected_cash_by_currency')->nullable();
            $table->json('counted_cash_by_currency')->nullable();
            $table->json('difference_by_currency')->nullable();
            $table->json('close_counted_cash_by_currency')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pos_cash_sessions', function (Blueprint $table): void {
            $table->dropColumn([
                'expected_cash_by_currency',
                'counted_cash_by_currency',
                'difference_by_currency',
                'close_counted_cash_by_currency',
            ]);
        });
    }
};
