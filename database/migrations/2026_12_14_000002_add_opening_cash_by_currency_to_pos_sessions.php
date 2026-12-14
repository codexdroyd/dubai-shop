<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_cash_sessions', function (Blueprint $table): void {
            $table->json('opening_cash_by_currency')->nullable()->after('opening_cash_amount');
        });
    }

    public function down(): void
    {
        Schema::table('pos_cash_sessions', function (Blueprint $table): void {
            $table->dropColumn('opening_cash_by_currency');
        });
    }
};
