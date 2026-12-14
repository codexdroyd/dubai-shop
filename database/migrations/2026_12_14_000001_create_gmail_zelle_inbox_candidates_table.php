<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gmail_zelle_inbox_candidates', function (Blueprint $table): void {
            $table->id();
            $table->string('gmail_message_id')->unique();
            $table->string('gmail_thread_id')->nullable();
            $table->timestamp('message_date')->nullable();
            $table->string('sender')->nullable();
            $table->string('subject')->nullable();
            $table->text('snippet')->nullable();
            $table->string('review_status')->default('unreviewed')->index();
            $table->text('review_note')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['review_status', 'message_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gmail_zelle_inbox_candidates');
    }
};
