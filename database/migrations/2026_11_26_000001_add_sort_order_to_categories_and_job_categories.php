<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Adds a `sort_order` column to categories and job_categories so the
     * API can return a deliberate, stable order (Backend Fix 1).
     * Existing rows are backfilled by id order within each parent, so the
     * current display order does not jump around.
     */
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->integer('sort_order')->default(0)->after('status');
        });

        Schema::table('job_categories', function (Blueprint $table) {
            $table->integer('sort_order')->default(0)->after('status');
        });

        // Backfill: number rows 1..n by id, grouped by parent, so the
        // current (insertion) order is preserved until someone reorders.
        $categories = DB::table('categories')
            ->select('id', 'parent_id')
            ->orderBy('id')
            ->get()
            ->groupBy('parent_id');

        foreach ($categories as $rows) {
            $order = 0;
            foreach ($rows as $row) {
                $order++;
                DB::table('categories')
                    ->where('id', $row->id)
                    ->update(['sort_order' => $order]);
            }
        }

        $jobs = DB::table('job_categories')
            ->select('id', 'category_id')
            ->orderBy('id')
            ->get()
            ->groupBy('category_id');

        foreach ($jobs as $rows) {
            $order = 0;
            foreach ($rows as $row) {
                $order++;
                DB::table('job_categories')
                    ->where('id', $row->id)
                    ->update(['sort_order' => $order]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('sort_order');
        });

        Schema::table('job_categories', function (Blueprint $table) {
            $table->dropColumn('sort_order');
        });
    }
};
