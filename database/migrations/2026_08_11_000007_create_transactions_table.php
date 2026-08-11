<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * transactions — a confirmed (or pending-confirmation) financial event
     * (Decision 13; spec: transaction-confirmation). `type` is a plain string so
     * the extensible TransactionType enum can grow without a migration. Amounts
     * are integer minor units (IRR has no minor subdivision, so rials). Persisted
     * only by Laravel actions after validation + confirmation — never by the AI.
     */
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type'); // TransactionType (string, extensible)
            $table->unsignedBigInteger('amount');
            $table->string('currency')->default('IRR');
            $table->string('counterparty')->nullable();
            $table->date('transaction_date');
            $table->date('due_date')->nullable();
            $table->string('description')->nullable();
            $table->foreignId('pending_interaction_id')->nullable()->constrained('pending_interactions')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'type']);
            $table->index(['user_id', 'counterparty']);
            $table->index('transaction_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
