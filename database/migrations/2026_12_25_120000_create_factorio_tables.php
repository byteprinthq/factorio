<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An installation that broke off half way is simply done again.
        if (! Schema::hasTable('factorio_plans')) {
            Schema::create('factorio_plans', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('server_id')->index();
                $table->unsignedInteger('user_id')->nullable();
                $table->unsignedBigInteger('at')->nullable()->index();
                $table->string('what', 10);
                $table->string('clock', 5)->nullable();
                $table->string('days', 7)->nullable();
                $table->string('zone', 64)->nullable();
                $table->string('message', 200)->nullable();
                $table->json('said')->nullable();
                $table->string('note', 20)->nullable();
            });
        }
        if (! Schema::hasTable('factorio_changes')) {
            Schema::create('factorio_changes', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('server_id')->index();
                $table->unsignedInteger('user_id')->nullable();
                $table->string('kind', 12);
                $table->string('was', 60)->nullable();
                $table->string('version', 60);
                $table->string('step', 12);
                $table->string('state', 12)->index();
                $table->string('why', 30)->nullable();
                $table->mediumText('data')->nullable();
                $table->unsignedSmallInteger('tries')->default(0);
                $table->unsignedBigInteger('beat')->default(0);
                $table->unsignedBigInteger('made')->default(0);
            });
        }
        if (! Schema::hasTable('factorio_accounts')) {
            Schema::create('factorio_accounts', function (Blueprint $table): void {
                $table->unsignedInteger('server_id')->primary();
                $table->string('name', 60);
                $table->text('token');
            });
        }
    }

    public function down(): void
    {
        foreach (['accounts', 'changes', 'plans'] as $table) {
            Schema::dropIfExists("factorio_$table");
        }
    }
};
