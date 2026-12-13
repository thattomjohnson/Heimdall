<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * heimdall-gusgato 0.10.0: admins keep the apps and tags in a library and assign them to users.
 *
 * A library entry is an items row with user_id -1 (no dashboard ever shows it). Each user who is
 * given it gets an ordinary items row of their own with library_id pointing at the entry, so their
 * order, pinned state and tile status stay theirs. for_everyone also gives it to users added later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->integer('library_id')->nullable()->index()->after('user_id');
            $table->boolean('for_everyone')->default(false)->after('library_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false)->after('public_front');
        });

        DB::table('users')->where('id', 1)->update(['is_admin' => true]);
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn(['library_id', 'for_everyone']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_admin');
        });
    }
};
