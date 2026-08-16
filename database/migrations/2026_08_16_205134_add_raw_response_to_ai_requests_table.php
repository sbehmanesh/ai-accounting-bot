<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add nullable raw_response JSON column to ai_requests for opt-in
     * raw LLM provider response storage (no index, no default).
     */
    public function up(): void
    {
        Schema::table('ai_requests', function (Blueprint $table) {
            $table->json('raw_response')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ai_requests', function (Blueprint $table) {
            $table->dropColumn('raw_response');
        });
    }
};
