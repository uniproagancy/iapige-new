<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_marketing_consents', function (Blueprint $table): void {
            $table->id();
            $table->string('phone', 13)->unique();
            $table->boolean('is_subscribed')->default(false);
            $table->timestamp('consented_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->string('text_version', 32)->nullable();
            $table->text('disclosure')->nullable();
            $table->string('locale', 2)->nullable();
            $table->string('source', 32)->nullable();
            $table->string('source_reference', 100)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('revision')->default(0);
            $table->text('withdrawal_token');
            $table->char('withdrawal_token_hash', 64)->unique();
            $table->timestamps();
            $table->index(['is_subscribed', 'consented_at']);
        });
        Schema::create('sms_marketing_consent_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sms_marketing_consent_id')->constrained()->restrictOnDelete();
            $table->string('action', 16);
            $table->unsignedInteger('revision');
            $table->string('source', 32);
            $table->string('source_reference', 100)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('text_version', 32);
            $table->text('disclosure');
            $table->string('locale', 2);
            $table->char('idempotency_key', 64)->nullable()->unique();
            $table->timestamp('created_at');
            $table->index(['sms_marketing_consent_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_marketing_consent_events');
        Schema::dropIfExists('sms_marketing_consents');
    }
};
