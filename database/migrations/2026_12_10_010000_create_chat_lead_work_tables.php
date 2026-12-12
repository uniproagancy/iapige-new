<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_chat_lead_work_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('callback_request_id')->unique()->constrained('callback_requests')->cascadeOnDelete();
            $table->string('status', 32);
            $table->timestamp('followup_at')->nullable();
            $table->timestamp('queue_at')->nullable();
            $table->string('requeued_from', 32)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('outcome_at')->nullable();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at')->nullable();
            $table->unsignedInteger('cycle')->default(0);
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();
            $table->index(['status', 'followup_at']);
        });

        Schema::create('sales_chat_lead_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('callback_request_id')->constrained('callback_requests')->cascadeOnDelete();
            $table->foreignId('work_state_id')->constrained('sales_chat_lead_work_states')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 32);
            $table->string('from', 32)->nullable();
            $table->string('to', 32);
            $table->unsignedInteger('cycle');
            $table->timestamp('due_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['callback_request_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_chat_lead_events');
        Schema::dropIfExists('sales_chat_lead_work_states');
    }
};
