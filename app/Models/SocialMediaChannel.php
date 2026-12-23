<?php

namespace App\Models;

use App\Models\Concerns\GeneratesCustomSequenceUuid;
use Database\Factories\SocialMediaChannelFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A Facebook Page or Instagram account connected through Meta. Its access token is stored encrypted and never leaves the server.
 */
class SocialMediaChannel extends Model
{
    use GeneratesCustomSequenceUuid;

    /** @use HasFactory<SocialMediaChannelFactory> */
    use HasFactory;

    protected $fillable = [
        'platform',
        'external_id',
        'page_id',
        'name',
        'username',
        'picture',
        'access_token',
        'needs_reconnect',
    ];

    protected $hidden = ['access_token'];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $attributes = [
        'needs_reconnect' => false,
    ];

    protected static function booted(): void
    {
        static::creating(function (self $channel): void {
            if (! is_string($channel->id) || trim($channel->id) === '') {
                $channel->id = static::generateCustomSequenceUuid('id');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'needs_reconnect' => 'boolean',
        ];
    }

    public function posts(): HasMany
    {
        return $this->hasMany(SocialMediaPost::class, 'channel_id', 'id');
    }

    public function latestStat(): HasOne
    {
        return $this->hasOne(SocialMediaChannelStat::class, 'channel_id', 'id')->ofMany('recorded_on', 'max');
    }

    public function isInstagram(): bool
    {
        return $this->platform === SocialMediaAccount::PLATFORM_INSTAGRAM;
    }
}
