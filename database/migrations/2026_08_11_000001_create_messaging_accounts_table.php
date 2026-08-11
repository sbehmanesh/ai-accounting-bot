<?php

use App\Enums\Platform;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * messaging_accounts — platform identity attached to an internal user
     * (Decision 4; spec: unified-identity). The same real person can have one
     * row per platform, all pointing at the same internal user.
     */
    public function up(): void
    {
        Schema::create('messaging_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Stored as a string and cast to App\Enums\Platform so adding a
            // platform is a code change, not a migration.
            $table->string('platform');
            $table->string('external_user_id');
            $table->string('username')->nullable();
            $table->string('display_name')->nullable();
            $table->json('metadata')->nullable();

            $table->timestamps();

            // One external identity maps to exactly one internal user per platform.
            $table->unique(['platform', 'external_user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messaging_accounts');
    }
};
