<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('marketing_attributions', function (Blueprint $t): void {
            $t->id();
            $t->string('subject_type', 12);
            $t->unsignedBigInteger('subject_id');
            $t->string('account_id', 32)->nullable();
            $t->string('campaign_id', 32)->nullable();
            $t->string('adset_id', 32)->nullable();
            $t->string('ad_id', 32)->nullable();
            $t->timestamp('touched_at')->nullable();
            $t->json('first_touch')->nullable();
            $t->timestamps();
            $t->unique(['subject_type','subject_id']);
            $t->index(['campaign_id', 'subject_type']);
        });
        Schema::create('marketing_ad_dimensions', function (Blueprint $t): void {
            $t->string('ad_id', 32)->primary();
            $t->string('account_id', 32);
            $t->string('campaign_id', 32);
            $t->string('adset_id', 32);
            $t->string('name', 255)->nullable();
            $t->string('campaign_name', 255)->nullable();
            $t->string('effective_status', 32)->nullable();
            $t->timestamp('observed_at');
            $t->json('metadata')->nullable();
            $t->index(['account_id', 'effective_status']);
        });
        Schema::create('marketing_daily_views', function (Blueprint $t): void {
            $t->id();
            $t->date('day');
            $t->unsignedBigInteger('product_id');
            $t->string('account_id', 32)->default('');
            $t->string('campaign_id', 32)->default('');
            $t->string('adset_id', 32)->default('');
            $t->string('ad_id', 32)->default('');
            $t->unsignedBigInteger('views')->default(0);
            $t->unique(['day','product_id','ad_id']);
            $t->index(['day','campaign_id']);
        });
        Schema::create('marketing_meta_daily', function (Blueprint $t): void {
            $t->id();
            $t->date('day');
            $t->date('period_start');
            $t->boolean('partial')->default(false);
            $t->string('account_id', 32);
            $t->string('currency', 3);
            $t->string('account_timezone', 64);
            $t->string('source', 32);
            $t->timestamp('observed_at');
            $t->decimal('fx_rate', 14, 6)->nullable();
            $t->json('campaigns');
            $t->json('ads')->nullable();
            $t->json('products')->nullable(); // null = unavailable, [] = verified complete zero rows
            $t->string('product_scope', 255)->nullable();
            $t->unique(['period_start','day','account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_meta_daily');
        Schema::dropIfExists('marketing_daily_views');
        Schema::dropIfExists('marketing_ad_dimensions');
        Schema::dropIfExists('marketing_attributions');
    }
};
