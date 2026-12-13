<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * heimdall-gusgato: which dashboard "/" shows each user ("glass" or "classic").
 * Null means the instance default (GUSGATO_DASH).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appearances', function (Blueprint $table) {
            $table->string('default_view', 8)->nullable()->after('accent');
        });
    }

    public function down(): void
    {
        Schema::table('appearances', function (Blueprint $table) {
            $table->dropColumn('default_view');
        });
    }
};
