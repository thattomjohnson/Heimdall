<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * heimdall-gusgato: an optional address the server checks instead of the tile's own
 * link, for apps whose public link sits behind Cloudflare Access or Tailscale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->string('status_url', 2048)->nullable()->after('url');
        });
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn('status_url');
        });
    }
};
