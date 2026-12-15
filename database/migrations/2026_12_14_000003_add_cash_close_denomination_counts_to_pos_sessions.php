<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_cash_sessions', function (Blueprint $table): void {
            $table->json('counted_cash_denominations')->nullable();
            $table->json('close_counted_cash_denominations')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pos_cash_sessions', function (Blueprint $table): void {
            $table->dropColumn(['counted_cash_denominations', 'close_counted_cash_denominations']);
        });
    }
};
