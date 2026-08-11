<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * pending_interactions — one active pending question/confirmation per user
     * (Decision 9; spec: conversation-context). The opaque token is carried in
     * inline-keyboard callback_data so callbacks resolve back to this row.
     */
    public function up(): void
    {
        Schema::create('pending_interactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type'); // clarification|confirmation (PendingInteractionType)
            $table->string('status')->default('active'); // PendingInteractionStatus
            $table->text('question')->nullable();
            $table->json('partial_intent')->nullable();
            $table->string('token')->unique();
            $table->string('pending_field')->nullable(); // which field a clarification resolves
            $table->timestamp('expires_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_interactions');
    }
};
