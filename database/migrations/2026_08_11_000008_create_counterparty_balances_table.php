<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * counterparty_balances — lightweight per-counterparty running balance
     * (Decision 13; spec: transaction-confirmation balance scenario).
     * owed_to_user: how much the counterparty owes this user.
     * owed_by_user: how much this user owes the counterparty.
     */
    public function up(): void
    {
        Schema::create('counterparty_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('counterparty_name');
            $table->unsignedBigInteger('owed_to_user')->default(0);
            $table->unsignedBigInteger('owed_by_user')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'counterparty_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('counterparty_balances');
    }
};
