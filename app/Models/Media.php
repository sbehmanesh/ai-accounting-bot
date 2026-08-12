<?php

namespace App\Models;

use App\Enums\MediaType;
use App\Enums\Platform;
use Database\Factories\MediaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Platform-normalized audio/image record (spec: media-handling).
 * Large files are temporary; the metadata + external_file_id are retained.
 */
class Media extends Model
{
    /** @use HasFactory<MediaFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'platform',
        'type',
        'mime_type',
        'size',
        'duration',
        'external_file_id',
        'storage_path',
        'metadata',
    ];

    /** @var array<string, string|class-string> */
    protected $casts = [
        'platform' => Platform::class,
        'type' => MediaType::class,
        'size' => 'integer',
        'duration' => 'integer',
        'metadata' => 'array',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
