<?php

namespace App\Services\Meta;

use App\Models\SocialMediaChannel;
use App\Models\SocialMediaPost;
use App\Services\Postiz\PostizPostPayload;
use App\Services\SocialMedia\SocialMediaGateway;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Posts to Facebook and Instagram without another server: channels and posts live in this application's database
 * and the scheduler sends what is due.
 */
class MetaGateway implements SocialMediaGateway
{
    private const MAX_INSTAGRAM_CAPTION = 2200;

    private const MAX_INSTAGRAM_HASHTAGS = 30;

    /**
     * Narrowest and widest images Instagram accepts (4:5 to 1.91:1), with a little room for rounding.
     */
    private const INSTAGRAM_RATIOS = [0.795, 1.915];

    private const INSIGHT_CACHE_SECONDS = 3600;

    /**
     * Longest range Instagram answers in one request.
     */
    private const INSTAGRAM_INSIGHT_DAYS = 30;

    private const INSTAGRAM_ACCOUNT_METRICS = [
        'reach' => 'Reach',
        'views' => 'Views',
        'profile_views' => 'Profile Views',
        'total_interactions' => 'Interactions',
        'likes' => 'Likes',
        'comments' => 'Comments',
        'saves' => 'Saves',
        'shares' => 'Shares',
    ];

    private const FACEBOOK_PAGE_METRICS = [
        'page_media_view' => 'Views',
        'page_post_engagements' => 'Engagements',
        'page_daily_follows_unique' => 'New Followers',
        'page_views_total' => 'Page Visits',
    ];

    private const INSTAGRAM_POST_METRICS = [
        'views' => 'Views',
        'reach' => 'Reach',
        'likes' => 'Likes',
        'comments' => 'Comments',
        'saved' => 'Saves',
        'shares' => 'Shares',
    ];

    private const FACEBOOK_POST_METRICS = [
        'post_media_view' => 'Views',
        'post_clicks' => 'Clicks',
    ];

    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly MetaMediaStore $media,
        private readonly MetaPostHistory $history,
    ) {}

    public function name(): string
    {
        return 'Meta';
    }

    public function requiredSettings(): array
    {
        return ['META_APP_ID', 'META_APP_SECRET'];
    }

    public function isConfigured(): bool
    {
        return $this->graph->isConfigured();
    }

    public function integrations(): array
    {
        return SocialMediaChannel::query()
            ->orderBy('name')
            ->get()
            ->map(fn (SocialMediaChannel $channel): array => [
                'id' => $channel->id,
                'name' => $channel->name,
                'identifier' => $channel->platform,
                'picture' => $channel->picture,
                'profile' => $channel->username,
                'disabled' => $channel->needs_reconnect,
            ])
            ->values()
            ->all();
    }

    public function deleteIntegration(string $integrationId): void
    {
        SocialMediaChannel::query()->whereKey($integrationId)->delete();
    }

    public function posts(CarbonInterface $start, CarbonInterface $end): array
    {
        return SocialMediaPost::query()
            ->with('channel')
            ->whereBetween('publish_at', [$start, $end])
            ->get()
            ->map(fn (SocialMediaPost $post): array => [
                'id' => $post->id,
                'content' => $post->content,
                'publishDate' => $post->publish_at->toIso8601String(),
                'state' => $post->state,
                'releaseUrl' => $post->permalink,
                'error' => $post->error,
                'integration' => [
                    'id' => $post->channel_id,
                    'name' => $post->channel->name,
                    'identifier' => $post->channel->platform,
                    'picture' => $post->channel->picture,
                ],
            ])
            ->values()
            ->all();
    }

    public function upload(UploadedFile $file): array
    {
        $path = $this->media->store($file);

        return ['id' => $path, 'path' => $path];
    }

    public function publish(string $type, CarbonInterface $publishAt, string $content, array $channels, array $media): void
    {
        $paths = array_column($media, 'path');
        $connectedChannels = SocialMediaChannel::query()->whereKey(array_column($channels, 'id'))->get();
        $isDraft = $type === PostizPostPayload::TYPE_DRAFT;

        try {
            $files = array_map(fn (string $path): array => $this->media->describe($path), $paths);
            $connectedChannels->each(fn (SocialMediaChannel $channel) => $this->ensureAccepted($channel, $content, $files, $isDraft));
        } catch (MetaException $exception) {
            $this->media->deleteUnused($paths);

            throw $exception;
        }

        $postIds = DB::transaction(fn (): Collection => $connectedChannels->map(
            fn (SocialMediaChannel $channel): string => SocialMediaPost::query()->create([
                'channel_id' => $channel->id,
                'state' => $isDraft ? SocialMediaPost::STATE_DRAFT : SocialMediaPost::STATE_QUEUE,
                'content' => $content,
                'media' => $files,
                'publish_at' => $publishAt,
            ])->id,
        ));

        if ($type === PostizPostPayload::TYPE_NOW) {
            $this->sendAfterResponse($postIds->all());
        }
    }

    /**
     * Change a post that is not published yet, which also gives a failed post a new chance.
     */
    public function updatePost(string $postId, string $type, CarbonInterface $publishAt, string $content): void
    {
        $post = SocialMediaPost::query()->with('channel')->find($postId);

        if ($post === null) {
            throw new MetaException('This post no longer exists.');
        }

        $isDraft = $type === PostizPostPayload::TYPE_DRAFT;

        if (! $isDraft && $post->channel->needs_reconnect) {
            throw new MetaException($post->channel->name.' lost its access to Meta. Click Add Social Media in the Hub and sign in again to renew it.');
        }

        $this->ensureAccepted($post->channel, $content, $post->media, $isDraft);
        $isUpdated = $this->changeablePost($postId)->update([
            'state' => $isDraft ? SocialMediaPost::STATE_DRAFT : SocialMediaPost::STATE_QUEUE,
            'content' => $content,
            'publish_at' => $publishAt,
            'retry_at' => null,
            'publishing_at' => null,
            'attempts' => 0,
            'container_id' => null,
            'container_created_at' => null,
            'error' => null,
        ]) === 1;

        if (! $isUpdated) {
            throw self::notChangeable();
        }

        if ($type === PostizPostPayload::TYPE_NOW) {
            $this->sendAfterResponse([$postId]);
        }
    }

    /**
     * Delete a post here and, when it is already public, on Facebook or Instagram first.
     */
    public function deletePost(string $postId): void
    {
        $post = SocialMediaPost::query()->with('channel')->find($postId);

        if ($post === null) {
            return;
        }

        if ($post->state === SocialMediaPost::STATE_PUBLISHED) {
            $this->deleteFromPlatform($post);
            $post->delete();
            $this->history->refresh($post->channel);

            return;
        }

        if ($this->changeablePost($postId)->delete() !== 1) {
            throw self::notChangeable();
        }

        $this->media->deleteUnused(array_column($post->media, 'path'));
    }

    public function analytics(string $integrationId, int $days): array
    {
        $channel = SocialMediaChannel::query()->find($integrationId) ?? throw new MetaException('This account is no longer connected to Meta.');

        return Cache::remember(
            "social-media.channel-insights.{$channel->id}.{$days}",
            self::INSIGHT_CACHE_SECONDS,
            fn (): array => $channel->isInstagram() ? $this->instagramAccountMetrics($channel, $days) : $this->facebookPageMetrics($channel, $days),
        );
    }

    public function postAnalytics(string $postId): array
    {
        $post = SocialMediaPost::query()->with('channel')->find($postId);

        if ($post === null || $post->platform_post_id === null) {
            return [];
        }

        return Cache::remember(
            "social-media.post-insights.{$post->id}",
            self::INSIGHT_CACHE_SECONDS,
            fn (): array => $post->channel->isInstagram() ? $this->instagramPostMetrics($post) : $this->facebookPostMetrics($post),
        );
    }

    private function deleteFromPlatform(SocialMediaPost $post): void
    {
        $platform = $post->channel->isInstagram() ? 'Instagram' : 'Facebook';

        if ($post->platform_post_id === null) {
            throw new MetaException("The CMS does not know the ID of this post. Delete it on {$platform} itself.");
        }

        try {
            $response = $this->graph->delete($post->platform_post_id, $post->channel->access_token);
        } catch (MetaException $exception) {
            if ($exception->isObjectMissing && $this->isGoneFromPlatform($post)) {
                return;
            }

            if ($exception->isTokenInvalid) {
                $post->channel->update(['needs_reconnect' => true]);
            }

            if ($exception->isPermissionMissing) {
                throw new MetaException("{$post->channel->name} has not allowed the CMS to delete posts. Click Add Social Media in the Hub, sign in to Meta again and allow every permission. Do not disconnect the account, because that removes its posts from the CMS. {$exception->getMessage()}");
            }

            throw $exception->isOutcomeUnknown
                ? new MetaException("Meta did not confirm whether this post was deleted from {$platform}. Click Delete again to check.")
                : $exception;
        }

        if (($response['success'] ?? null) !== true) {
            throw new MetaException("Meta did not delete this post from {$platform}.");
        }
    }

    /**
     * Meta gives the same answer for a deleted post and for one the token may not see. The post counts as gone
     * only when it cannot be read either while the account itself still can.
     */
    private function isGoneFromPlatform(SocialMediaPost $post): bool
    {
        $token = $post->channel->access_token;

        try {
            $this->graph->get($post->channel->external_id, ['fields' => 'id'], $token);
        } catch (MetaException) {
            return false;
        }

        try {
            $this->graph->get((string) $post->platform_post_id, ['fields' => 'id'], $token);
        } catch (MetaException $exception) {
            return $exception->isObjectMissing;
        }

        return false;
    }

    private static function notChangeable(): MetaException
    {
        return new MetaException('This post is being sent or is already published, so it can no longer be changed here.');
    }

    /**
     * An unpublished post that no process is sending at this moment.
     *
     * @return Builder<SocialMediaPost>
     */
    private function changeablePost(string $postId): Builder
    {
        return SocialMediaPost::query()
            ->whereKey($postId)
            ->where('state', '!=', SocialMediaPost::STATE_PUBLISHED)
            ->where(fn ($query) => $query->whereNull('locked_until')->orWhere('locked_until', '<', now()));
    }

    /**
     * Send the posts once the browser has its answer. The scheduler picks up whatever is left.
     *
     * @param  list<string>  $postIds
     */
    private function sendAfterResponse(array $postIds): void
    {
        dispatch(function () use ($postIds): void {
            foreach ($postIds as $postId) {
                app(MetaPostPublisher::class)->publish($postId);
            }
        })->afterResponse();
    }

    /**
     * Refuse a post Facebook or Instagram would reject, while the person who wrote it can still fix it.
     *
     * @param  list<array{path: string, type: string, ratio: ?float}>  $files
     */
    private function ensureAccepted(SocialMediaChannel $channel, string $content, array $files, bool $isDraft): void
    {
        if (count($files) > 1 && in_array(SocialMediaPost::MEDIA_VIDEO, array_column($files, 'type'), true)) {
            throw new MetaException('A post can have several images or one video, not both.');
        }

        if (! $channel->isInstagram() || $isDraft) {
            return;
        }

        if ($files === []) {
            throw new MetaException('Instagram posts need at least one image or video.');
        }

        if (mb_strlen($content) > self::MAX_INSTAGRAM_CAPTION) {
            throw new MetaException('Instagram captions may have at most 2,200 characters.');
        }

        if (preg_match_all('/#[\p{L}\p{N}_]+/u', $content) > self::MAX_INSTAGRAM_HASHTAGS) {
            throw new MetaException('Instagram captions may have at most 30 hashtags.');
        }

        foreach ($files as $file) {
            if ($file['ratio'] !== null && ($file['ratio'] < self::INSTAGRAM_RATIOS[0] || $file['ratio'] > self::INSTAGRAM_RATIOS[1])) {
                throw new MetaException('Instagram images must be between 4:5 (portrait) and 1.91:1 (landscape). Crop the image and try again.');
            }
        }

        if (! $this->media->isPubliclyReachable()) {
            throw MetaPostPublisher::mediaNotReachable();
        }
    }

    /**
     * Reach counts people once per range, so it is left out when the period needs several ranges.
     *
     * @return list<array{label: string, value: int|float|null}>
     */
    private function instagramAccountMetrics(SocialMediaChannel $channel, int $days): array
    {
        $metrics = $days > self::INSTAGRAM_INSIGHT_DAYS
            ? array_diff_key(self::INSTAGRAM_ACCOUNT_METRICS, ['reach' => true])
            : self::INSTAGRAM_ACCOUNT_METRICS;
        $totals = [];
        $end = CarbonImmutable::now();
        $start = $end->subDays($days);

        for ($rangeStart = $start; $rangeStart->lt($end); $rangeStart = $rangeEnd) {
            $rangeEnd = $rangeStart->addDays(self::INSTAGRAM_INSIGHT_DAYS)->min($end);
            $response = $this->graph->get("{$channel->external_id}/insights", [
                'metric' => implode(',', array_keys($metrics)),
                'period' => 'day',
                'metric_type' => 'total_value',
                'since' => $rangeStart->getTimestamp(),
                'until' => $rangeEnd->getTimestamp(),
            ], $channel->access_token);

            foreach ($this->metricValues($response) as $name => $value) {
                $totals[$name] = ($totals[$name] ?? 0) + $value;
            }
        }

        return $this->labelled($totals, $metrics);
    }

    /**
     * @return list<array{label: string, value: int|float|null}>
     */
    private function facebookPageMetrics(SocialMediaChannel $channel, int $days): array
    {
        return $this->labelled($this->separateMetrics($channel, $channel->external_id, array_keys(self::FACEBOOK_PAGE_METRICS), [
            'period' => 'day',
            'since' => now()->subDays($days)->getTimestamp(),
            'until' => now()->getTimestamp(),
        ]), self::FACEBOOK_PAGE_METRICS);
    }

    /**
     * @return list<array{label: string, value: int|float|null}>
     */
    private function instagramPostMetrics(SocialMediaPost $post): array
    {
        return $this->labelled($this->metricValues($this->graph->get("{$post->platform_post_id}/insights", [
            'metric' => implode(',', array_keys(self::INSTAGRAM_POST_METRICS)),
        ], $post->channel->access_token)), self::INSTAGRAM_POST_METRICS);
    }

    /**
     * Reactions and comments come from the post itself, the other figures from its insights.
     *
     * @return list<array{label: string, value: int|float|null}>
     */
    private function facebookPostMetrics(SocialMediaPost $post): array
    {
        $counts = $this->graph->get((string) $post->platform_post_id, [
            'fields' => 'reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0)',
        ], $post->channel->access_token);
        $metrics = [];

        foreach (['reactions' => 'Reactions', 'comments' => 'Comments'] as $field => $label) {
            if (is_numeric($counts[$field]['summary']['total_count'] ?? null)) {
                $metrics[] = ['label' => $label, 'value' => $counts[$field]['summary']['total_count'] + 0];
            }
        }

        try {
            $insights = $this->separateMetrics($post->channel, (string) $post->platform_post_id, array_keys(self::FACEBOOK_POST_METRICS), ['period' => 'lifetime']);
        } catch (MetaException) {
            $insights = [];
        }

        return [...$this->labelled($insights, self::FACEBOOK_POST_METRICS), ...$metrics];
    }

    /**
     * Ask for each metric on its own, because Meta refuses the whole request when it has retired one of them.
     *
     * @param  list<string>  $metrics
     * @param  array<string, mixed>  $query
     * @return array<string, int|float>
     */
    private function separateMetrics(SocialMediaChannel $channel, string $objectId, array $metrics, array $query): array
    {
        $values = [];
        $failure = null;

        foreach ($metrics as $metric) {
            try {
                $values += $this->metricValues($this->graph->get("{$objectId}/insights", ['metric' => $metric, ...$query], $channel->access_token));
            } catch (MetaException $exception) {
                $failure = $exception;
            }
        }

        if ($values === [] && $failure !== null) {
            throw $failure;
        }

        return $values;
    }

    /**
     * Totals by metric name, from either a single total or a list of daily values.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, int|float>
     */
    private function metricValues(array $response): array
    {
        return collect(is_array($response['data'] ?? null) ? $response['data'] : [])
            ->filter(fn (mixed $metric): bool => is_array($metric) && is_string($metric['name'] ?? null))
            ->mapWithKeys(fn (array $metric): array => [
                $metric['name'] => is_numeric($metric['total_value']['value'] ?? null)
                    ? $metric['total_value']['value'] + 0
                    : collect($metric['values'] ?? [])->pluck('value')->filter(fn (mixed $value): bool => is_numeric($value))->sum(),
            ])
            ->all();
    }

    /**
     * @param  array<string, int|float>  $values
     * @param  array<string, string>  $labels
     * @return list<array{label: string, value: int|float|null}>
     */
    private function labelled(array $values, array $labels): array
    {
        return collect($labels)
            ->filter(fn (string $label, string $name): bool => array_key_exists($name, $values))
            ->map(fn (string $label, string $name): array => ['label' => $label, 'value' => $values[$name]])
            ->values()
            ->all();
    }
}
