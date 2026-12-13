<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * heimdall-gusgato: the last status check of each tile, written by `gusgato:status`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_statuses', function (Blueprint $table) {
            $table->unsignedInteger('item_id')->primary();
            $table->string('state', 8); // up | down
            $table->unsignedSmallInteger('http_code')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('error', 120)->nullable();
            $table->timestamp('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_statuses');
    }
};
