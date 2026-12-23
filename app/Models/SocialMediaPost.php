<?php

namespace App\Models;

use App\Models\Concerns\GeneratesCustomSequenceUuid;
use App\Services\Postiz\PostizClient;
use Database\Factories\SocialMediaPostFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A post for one channel that the CMS publishes to Meta itself. States share their values with Postiz, so the post list shows both alike.
 */
class SocialMediaPost extends Model
{
    public const STATE_QUEUE = PostizClient::STATE_QUEUE;

    public const STATE_PUBLISHED = PostizClient::STATE_PUBLISHED;

    public const STATE_ERROR = PostizClient::STATE_ERROR;

    public const STATE_DRAFT = PostizClient::STATE_DRAFT;

    public const MEDIA_IMAGE = 'image';

    public const MEDIA_VIDEO = 'video';

    use GeneratesCustomSequenceUuid;

    /** @use HasFactory<SocialMediaPostFactory> */
    use HasFactory;

    protected $fillable = [
        'channel_id',
        'state',
        'content',
        'media',
        'publish_at',
        'retry_at',
        'locked_until',
        'publishing_at',
        'attempts',
        'container_id',
        'container_created_at',
        'platform_post_id',
        'permalink',
        'error',
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected static function booted(): void
    {
        static::creating(function (self $post): void {
            if (! is_string($post->id) || trim($post->id) === '') {
                $post->id = static::generateCustomSequenceUuid('id');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'media' => 'array',
            'publish_at' => 'immutable_datetime',
            'retry_at' => 'immutable_datetime',
            'locked_until' => 'immutable_datetime',
            'publishing_at' => 'immutable_datetime',
            'container_created_at' => 'immutable_datetime',
            'attempts' => 'integer',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(SocialMediaChannel::class, 'channel_id', 'id');
    }
}
