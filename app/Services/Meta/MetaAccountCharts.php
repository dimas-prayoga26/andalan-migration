<?php

namespace App\Services\Meta;

use App\Models\SocialMediaChannel;
use App\Models\SocialMediaChannelStat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Prepares the charts on the analytics page of one connected account.
 */
class MetaAccountCharts
{
    private const CACHE_SECONDS = 3600;

    private const MONTHS = 12;

    /**
     * Charts from top to bottom.
     */
    private const ORDER = ['posts', 'followers', 'following', 'new-followers', 'audience', 'interactions', 'formats'];

    /**
     * Longest range Instagram answers in one request, and the furthest it looks back for new followers.
     */
    private const INSTAGRAM_RANGE_DAYS = 30;

    /**
     * Meta closes its days at midnight in this time zone.
     */
    private const META_TIMEZONE = 'America/Los_Angeles';

    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly MetaPostHistory $history,
    ) {}

    /**
     * @return array{charts: list<array{id: string, title: string, note: string, type: string, unit: string, points: list<array{label: string, value: int|float, detail: ?string}>}>, errors: list<string>}
     */
    public function for(SocialMediaChannel $channel, int $days): array
    {
        $errors = [];
        $attempt = function (callable $charts) use (&$errors): array {
            try {
                return $charts();
            } catch (MetaException $exception) {
                $errors[] = $exception->getMessage();

                return [];
            }
        };

        $charts = [
            ...$attempt(fn (): array => $this->postCharts($channel)),
            ...$attempt(fn (): array => $this->followerCharts($channel, $days)),
            ...$attempt(fn (): array => [$this->audienceChart($channel, $days)]),
        ];

        usort($charts, fn (array $first, array $second): int => array_search($first['id'], self::ORDER, true) <=> array_search($second['id'], self::ORDER, true));

        return ['charts' => $charts, 'errors' => array_values(array_unique($errors))];
    }

    /**
     * Posts and their likes and comments over the last twelve months, this month included.
     *
     * @return list<array<string, mixed>>
     */
    private function postCharts(SocialMediaChannel $channel): array
    {
        $thisMonth = CarbonImmutable::now()->startOfMonth();
        $firstMonth = $thisMonth->subMonths(self::MONTHS - 1);
        $posts = collect($this->history->between($channel, $firstMonth, $thisMonth->endOfMonth()));
        $postsByMonth = $posts->groupBy(fn (array $post): string => CarbonImmutable::parse($post['publishedAt'])->setTimezone(config('app.timezone'))->format('Y-m'));
        $months = collect(range(0, self::MONTHS - 1))->map(fn (int $offset): CarbonImmutable => $firstMonth->addMonths($offset));

        return [
            $this->chart('posts', 'Posts per month', 'Everything published on the account in the last 12 months, also outside the CMS.', 'column', 'posts', $months
                ->map(fn (CarbonImmutable $month): array => $this->point($month->format('M Y'), $postsByMonth->get($month->format('Y-m'), collect())->count()))),
            $this->chart('interactions', 'Likes and comments per post', 'Average for the posts of each month. Months without posts are left out.', 'column', 'per post', $months
                ->map(fn (CarbonImmutable $month): ?array => $this->averagePoint($month->format('M Y'), $postsByMonth->get($month->format('Y-m'), collect())))
                ->filter()),
            $this->chart('formats', 'Likes and comments by type of post', 'Average per post over the last 12 months.', 'bar', 'per post', $posts
                ->groupBy('format')
                ->map(fn (Collection $formatPosts, string $format): ?array => $this->averagePoint($format, $formatPosts))
                ->filter()
                ->sortByDesc('value')),
        ];
    }

    /**
     * Follower totals come from the figures the CMS records each day. Facebook also keeps its own history.
     *
     * @return list<array<string, mixed>>
     */
    private function followerCharts(SocialMediaChannel $channel, int $days): array
    {
        $stats = SocialMediaChannelStat::query()
            ->where('channel_id', $channel->id)
            ->where('recorded_on', '>', today()->subDays($days)->toDateString())
            ->orderBy('recorded_on')
            ->get();
        $followers = $stats->whereNotNull('followers')->mapWithKeys(fn (SocialMediaChannelStat $stat): array => [$stat->recorded_on->toDateString() => $stat->followers]);
        $newFollowerDays = $channel->isInstagram() ? min($days, self::INSTAGRAM_RANGE_DAYS - 1) : $days;
        $firstRecordedOn = SocialMediaChannelStat::query()->where('channel_id', $channel->id)->min('recorded_on');
        $recordedNote = 'Recorded by the CMS once a day'.($firstRecordedOn === null ? '.' : ' since '.CarbonImmutable::parse($firstRecordedOn)->format('d M Y').'.');

        if (! $channel->isInstagram()) {
            $followers = collect($this->dailyValues($channel, 'page_follows', $days))->merge($followers)->sortKeys();
        }

        $charts = [
            $this->chart('followers', 'Followers', $channel->isInstagram() ? $recordedNote : "Total at the end of each day, last {$days} days.", 'line', 'followers', $this->datePoints($followers)),
        ];

        if ($channel->isInstagram()) {
            $charts[] = $this->chart('following', 'Following', $recordedNote, 'line', 'accounts', $this->datePoints(
                $stats->whereNotNull('following')->mapWithKeys(fn (SocialMediaChannelStat $stat): array => [$stat->recorded_on->toDateString() => $stat->following]),
            ));
        }

        $charts[] = $this->chart('new-followers', 'New followers per day', "Last {$newFollowerDays} days. People who stopped following are not subtracted.", 'column', 'new followers', $this->datePoints(
            collect($this->dailyValues($channel, $channel->isInstagram() ? 'follower_count' : 'page_daily_follows_unique', $newFollowerDays)),
        ));

        return $charts;
    }

    /**
     * @return array<string, mixed>
     */
    private function audienceChart(SocialMediaChannel $channel, int $days): array
    {
        return $channel->isInstagram()
            ? $this->chart('audience', 'Accounts reached per day', "Last {$days} days.", 'line', 'accounts', $this->datePoints(collect($this->dailyValues($channel, 'reach', $days))))
            : $this->chart('audience', 'Views per day', "Last {$days} days.", 'line', 'views', $this->datePoints(collect($this->dailyValues($channel, 'page_media_view', $days))));
    }

    /**
     * Daily values of one account metric by date.
     *
     * @return array<string, int|float>
     */
    private function dailyValues(SocialMediaChannel $channel, string $metric, int $days): array
    {
        return Cache::remember("social-media.daily-values.{$channel->id}.{$metric}.{$days}", self::CACHE_SECONDS, function () use ($channel, $metric, $days): array {
            $values = [];
            $end = CarbonImmutable::now();

            for ($rangeStart = $end->subDays($days); $rangeStart->lt($end); $rangeStart = $rangeEnd) {
                $rangeEnd = $rangeStart->addDays(self::INSTAGRAM_RANGE_DAYS)->min($end);
                $response = $this->graph->get("{$channel->external_id}/insights", [
                    'metric' => $metric,
                    'period' => 'day',
                    'since' => $rangeStart->getTimestamp(),
                    'until' => $rangeEnd->getTimestamp(),
                ], $channel->access_token);

                foreach ($response['data'][0]['values'] ?? [] as $day) {
                    if (is_numeric($day['value'] ?? null) && is_string($day['end_time'] ?? null)) {
                        $date = CarbonImmutable::parse($day['end_time'])->setTimezone(self::META_TIMEZONE)->subSecond()->toDateString();
                        $values[$date] = $day['value'] + 0;
                    }
                }
            }

            ksort($values);

            return $values;
        });
    }

    /**
     * Average likes and comments of the posts whose figures Meta shows, or nothing when it shows none.
     *
     * @param  Collection<int, array<string, mixed>>  $posts
     * @return array{label: string, value: int|float, detail: ?string}|null
     */
    private function averagePoint(string $label, Collection $posts): ?array
    {
        $countedPosts = $posts->filter(fn (array $post): bool => $post['likes'] !== null || $post['comments'] !== null);

        if ($countedPosts->isEmpty()) {
            return null;
        }

        $average = $countedPosts->avg(fn (array $post): int => (int) $post['likes'] + (int) $post['comments']);

        return $this->point($label, round((float) $average, 1), $countedPosts->count().' '.str('post')->plural($countedPosts->count()));
    }

    /**
     * @param  Collection<string, int|float>  $valuesByDate
     * @return Collection<int, array{label: string, value: int|float, detail: ?string}>
     */
    private function datePoints(Collection $valuesByDate): Collection
    {
        return $valuesByDate->map(fn (int|float $value, string $date): array => $this->point(CarbonImmutable::parse($date)->format('d M Y'), $value))->values();
    }

    /**
     * @return array{label: string, value: int|float, detail: ?string}
     */
    private function point(string $label, int|float $value, ?string $detail = null): array
    {
        return ['label' => $label, 'value' => $value, 'detail' => $detail];
    }

    /**
     * @param  Collection<array-key, array{label: string, value: int|float, detail: ?string}>  $points
     * @return array<string, mixed>
     */
    private function chart(string $id, string $title, string $note, string $type, string $unit, Collection $points): array
    {
        return ['id' => $id, 'title' => $title, 'note' => $note, 'type' => $type, 'unit' => $unit, 'points' => $points->values()->all()];
    }
}
