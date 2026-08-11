<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * webhook_updates — durable idempotency record (Decision 7; spec:
     * messaging-platforms idempotency). A unique (platform, external_update_id)
     * constraint makes redelivery a no-op that survives restarts.
     */
    public function up(): void
    {
        Schema::create('webhook_updates', function (Blueprint $table) {
            $table->id();
            $table->string('platform');
            $table->string('external_update_id');
            $table->string('payload_hash')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['platform', 'external_update_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_updates');
    }
};
