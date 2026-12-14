<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sms_marketing_campaigns', 'audience_filters')) {
            Schema::table('sms_marketing_campaigns', function (Blueprint $table): void {
                $table->json('audience_filters')->nullable();
            });
        }
        if (! Schema::hasColumn('sms_marketing_deliveries', 'personalization_context')) {
            Schema::table('sms_marketing_deliveries', function (Blueprint $table): void {
                $table->json('personalization_context')->nullable();
            });
        }
        if (Schema::hasTable('sms_marketing_preview_tests')) {
            return;
        }
        Schema::create('sms_marketing_preview_tests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('sms_marketing_campaigns')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('sample_delivery_id')->constrained('sms_marketing_deliveries')->restrictOnDelete();
            $table->text('phone');
            $table->char('destination_hash', 64);
            $table->text('attestation');
            $table->dateTime('attested_at');
            $table->text('message');
            $table->string('state', 20);
            $table->text('withdrawal_token');
            $table->char('withdrawal_token_hash', 64)->unique();
            $table->timestamp('withdrawn_at')->nullable();
            $table->dateTime('reserved_at');
            $table->timestamp('provider_attempted_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->integer('provider_code')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'destination_hash'], 'sms_preview_campaign_destination_unique');
            $table->index(['actor_id', 'attested_at'], 'sms_preview_actor_time_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_marketing_preview_tests');
        Schema::table('sms_marketing_deliveries', function (Blueprint $table): void {
            $table->dropColumn('personalization_context');
        });
        Schema::table('sms_marketing_campaigns', function (Blueprint $table): void {
            $table->dropColumn('audience_filters');
        });
    }
};
