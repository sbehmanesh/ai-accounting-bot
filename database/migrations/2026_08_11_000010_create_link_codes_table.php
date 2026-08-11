<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * link_codes — minimal /link flow to attach a second platform identity to an
     * existing internal user (Decision 13 / Non-Goals; spec: unified-identity).
     */
    public function up(): void
    {
        Schema::create('link_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code')->unique();
            $table->string('platform')->nullable(); // platform the code was generated on
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('link_codes');
    }
};
