<?php

namespace App\Services\Meta;

use App\Models\SocialMediaChannel;
use App\Models\SocialMediaChannelStat;
use Illuminate\Support\Facades\Cache;

/**
 * Stores the totals of every connected account about once an hour, keeping the last figures of each day.
 */
class MetaStatsRecorder
{
    public const FRESH_KEY = 'social-media.stats-are-fresh';

    private const REFRESH_SECONDS = 3600;

    public function __construct(private readonly MetaPostHistory $history) {}

    /**
     * Record all accounts, unless that already happened within the hour.
     */
    public function recordDue(): int
    {
        if (! Cache::add(self::FRESH_KEY, true, self::REFRESH_SECONDS)) {
            return 0;
        }

        return SocialMediaChannel::query()
            ->where('needs_reconnect', false)
            ->get()
            ->filter(fn (SocialMediaChannel $channel): bool => $this->record($channel))
            ->count();
    }

    /**
     * Let the next scheduler run record again, for example because an account was just connected.
     */
    public static function requestRefresh(): void
    {
        Cache::forget(self::FRESH_KEY);
    }

    private function record(SocialMediaChannel $channel): bool
    {
        try {
            $totals = $this->history->totals($channel);
        } catch (MetaException $exception) {
            if ($exception->isTokenInvalid) {
                $channel->update(['needs_reconnect' => true]);
            }

            return false;
        }

        SocialMediaChannelStat::query()->updateOrCreate(
            ['channel_id' => $channel->id, 'recorded_on' => today()->toDateString()],
            $totals,
        );

        return true;
    }
}
