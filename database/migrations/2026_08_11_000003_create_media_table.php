<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * media — platform-normalized audio/image record (spec: media-handling).
     * Large files are temporary; we keep the metadata + external_file_id so the
     * bytes can be re-fetched within the platform's validity window.
     */
    public function up(): void
    {
        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform');
            $table->string('type'); // audio|image (cast to MediaType)
            $table->string('mime_type');
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('duration')->nullable(); // seconds (audio)
            $table->string('external_file_id');
            $table->string('storage_path')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('user_id');
            $table->index(['platform', 'external_file_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media');
    }
};
