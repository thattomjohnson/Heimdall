<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * heimdall-gusgato: true once a user has saved a widget layout, so a layout
 * they emptied stays empty instead of reading as "first visit, use defaults".
 * Users who already have widget rows count as having saved one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appearances', function (Blueprint $table) {
            $table->boolean('layout_saved')->default(false)->after('default_view');
        });

        $now = now();
        $ids = DB::table('widgets')->distinct()->pluck('user_id');
        foreach ($ids as $id) {
            $updated = DB::table('appearances')->where('user_id', $id)->update(['layout_saved' => true]);
            if (! $updated) {
                DB::table('appearances')->insert([
                    'user_id' => $id, 'layout_saved' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('appearances', function (Blueprint $table) {
            $table->dropColumn('layout_saved');
        });
    }
};
