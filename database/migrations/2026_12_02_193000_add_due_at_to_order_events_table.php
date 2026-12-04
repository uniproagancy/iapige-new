<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEADLINE_INDEX = 'order_events_followup_deadline_index';

    public function up(): void
    {
        if (! Schema::hasColumn('order_events', 'due_at')) {
            Schema::table('order_events', function (Blueprint $table): void {
                $table->dateTime('due_at')->nullable();
            });
        }

        if (! Schema::hasIndex('order_events', self::DEADLINE_INDEX)) {
            Schema::table('order_events', function (Blueprint $table): void {
                $table->index(['type', 'due_at'], self::DEADLINE_INDEX);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('order_events', self::DEADLINE_INDEX)) {
            Schema::table('order_events', function (Blueprint $table): void {
                $table->dropIndex(self::DEADLINE_INDEX);
            });
        }

        if (Schema::hasColumn('order_events', 'due_at')) {
            Schema::table('order_events', function (Blueprint $table): void {
                $table->dropColumn('due_at');
            });
        }
    }
};
