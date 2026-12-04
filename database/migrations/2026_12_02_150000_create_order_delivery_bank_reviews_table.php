<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_delivery_bank_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_delivery_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('bank', 16);
            $table->string('payment_type', 16);
            $table->string('payment_code', 191);
            $table->bigInteger('amount_cents');
            $table->string('status', 16);
            $table->text('comment')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at');
            $table->foreignId('suspension_event_id')->nullable()->constrained('order_events')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_delivery_bank_reviews');
    }
};
