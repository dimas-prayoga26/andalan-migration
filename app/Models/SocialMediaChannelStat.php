<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Followers, following and post totals of a connected account on one day. Facebook Pages have no following total.
 */
class SocialMediaChannelStat extends Model
{
    protected $fillable = [
        'channel_id',
        'recorded_on',
        'followers',
        'following',
        'posts',
    ];

    protected function casts(): array
    {
        return [
            'recorded_on' => 'immutable_date:Y-m-d',
            'followers' => 'integer',
            'following' => 'integer',
            'posts' => 'integer',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(SocialMediaChannel::class, 'channel_id', 'id');
    }
}
