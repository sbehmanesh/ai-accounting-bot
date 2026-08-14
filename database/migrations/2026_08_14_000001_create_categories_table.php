<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * categories — the seeded fixed set of major Persian expense/income
     * categories (Decision 5; spec: transaction-categorization). `kind` is a
     * plain string (expense|income) so the CategoryKind enum can grow without a
     * migration. Seeded (not user-owned); rows are referenced by
     * `transactions.category_id`.
     */
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name'); // Persian display name
            $table->string('slug')->unique(); // stable machine key
            $table->string('kind'); // expense|income
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
