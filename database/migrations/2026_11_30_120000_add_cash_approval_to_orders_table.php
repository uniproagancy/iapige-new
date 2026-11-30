<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* A large order paid to the courier is goods handed over on a promise, so
   one above the shop's limit waits for the owner's yes before it is closed.
   The approved total is kept so that an order grown after the yes asks
   again rather than riding on an approval given for less. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('cash_approved_at')->nullable()->after('paid_at');
            $table->foreignId('cash_approved_by')->nullable()->after('cash_approved_at')
                ->constrained('users')->nullOnDelete();
            $table->decimal('cash_approved_total', 10, 2)->nullable()->after('cash_approved_by');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_approved_by');
            $table->dropColumn(['cash_approved_at', 'cash_approved_total']);
        });
    }
};
