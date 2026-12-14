<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_marketing_owner_test_consents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->text('phone');
            $table->char('phone_hash', 64)->unique();
            $table->boolean('is_active')->default(true);
            $table->string('source', 32)->default('owner_test');
            $table->string('source_reference', 80)->unique();
            $table->string('text_version', 32);
            $table->text('disclosure');
            $table->string('locale', 2);
            $table->timestamp('consented_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->text('withdrawal_token');
            $table->char('withdrawal_token_hash', 64)->unique();
            $table->timestamps();
        });
        Schema::create('sms_marketing_test_sends', function (Blueprint $table): void {
            $table->id();
            // Reserve before HTTP; every outcome, including a crash, prevents an automatic resend.
            $table->char('destination_hash', 64)->unique();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('consent_kind', 16);
            $table->unsignedBigInteger('consent_id');
            $table->unsignedInteger('consent_revision');
            $table->string('state', 16);
            $table->timestamp('reserved_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->integer('provider_code')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_marketing_test_sends');
        Schema::dropIfExists('sms_marketing_owner_test_consents');
    }
};
