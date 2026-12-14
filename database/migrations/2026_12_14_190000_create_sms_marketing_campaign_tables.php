<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_marketing_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('state', 16);
            $table->text('body');
            $table->json('statuses');
            $table->char('confirmation_token_hash', 64);
            $table->timestamp('preview_expires_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('sms_marketing_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('sms_marketing_campaigns')->restrictOnDelete();
            $table->foreignId('consent_id')->constrained('sms_marketing_consents')->restrictOnDelete();
            $table->unsignedInteger('consent_revision');
            $table->text('phone');
            $table->char('destination_hash', 64);
            // Historical targeting snapshot; customer/order deletion never destroys this audit.
            $table->unsignedBigInteger('order_id');
            $table->string('order_number', 100);
            $table->string('order_status', 32);
            $table->string('order_saved_status', 32);
            $table->text('interest');
            $table->char('interest_signature', 64);
            $table->text('message');
            $table->string('state', 16);
            $table->string('reason_code', 40)->nullable();
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('provider_attempted_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->integer('provider_code')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'consent_id']);
            $table->index(['destination_hash', 'provider_attempted_at'], 'sms_campaign_cooldown');
            $table->index(['campaign_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_marketing_deliveries');
        Schema::dropIfExists('sms_marketing_campaigns');
    }
};
