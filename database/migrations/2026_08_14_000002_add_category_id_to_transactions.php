<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nullable FK + composite index (Decision 5; spec: transaction-categorization).
     * Nullable so existing rows stay valid (`null` → «بدون دسته») with no backfill.
     * The `[user_id, category_id]` index backs the per-category summary `groupBy`
     * and category-filtered list queries.
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('category_id')
                ->nullable()
                ->constrained('categories')
                ->nullOnDelete();
            $table->index(['user_id', 'category_id']);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'category_id']);
            $table->dropForeign(['category_id']);
            $table->dropColumn('category_id');
        });
    }
};
