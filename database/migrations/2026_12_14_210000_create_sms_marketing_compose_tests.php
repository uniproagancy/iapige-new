<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sms_marketing_compose_tests')) {
            return;
        }
        Schema::create('sms_marketing_compose_tests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->char('request_hash', 64)->unique();
            $table->char('session_hash', 64);
            $table->char('payload_hash', 64);
            $table->text('phone');
            $table->char('destination_hash', 64);
            $table->text('message');
            $table->json('product_context')->nullable();
            $table->text('attestation');
            $table->dateTime('attested_at');
            $table->string('state', 20);
            $table->text('withdrawal_token');
            $table->char('withdrawal_token_hash', 64)->unique();
            $table->dateTime('withdrawn_at')->nullable();
            $table->dateTime('reserved_at');
            $table->dateTime('provider_attempted_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->integer('provider_code')->nullable();
            $table->timestamps();
            $table->index(['actor_id', 'attested_at'], 'sms_compose_actor_time_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_marketing_compose_tests');
    }
};
