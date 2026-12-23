<?php

namespace App\Services\Meta;

use App\Models\SocialMediaChannel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Reads what is public on a connected Facebook Page or Instagram account, including posts made outside the CMS.
 */
class MetaPostHistory
{
    private const CACHE_SECONDS = 900;

    private const PAGE_SIZE = 100;

    /**
     * Stops a runaway listing. Instagram itself lists at most 10,000 posts.
     */
    private const MAX_PAGES = 100;

    private const INSTAGRAM_FIELDS = 'id,caption,media_type,media_product_type,timestamp,permalink,like_count,comments_count';

    private const FACEBOOK_FIELDS = 'id,message,created_time,permalink_url,attachments{media_type,target{id}},reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0)';

    public function __construct(private readonly MetaGraphClient $graph) {}

    /**
     * Posts published in the range, newest first.
     *
     * @return list<array{ids: list<string>, content: string, publishedAt: string, permalink: ?string, likes: ?int, comments: ?int, format: string}>
     */
    public function between(SocialMediaChannel $channel, CarbonInterface $start, CarbonInterface $end): array
    {
        return Cache::remember(
            implode('.', ['social-media.post-history', $channel->id, $this->version($channel), $start->getTimestamp(), $end->getTimestamp()]),
            self::CACHE_SECONDS,
            function () use ($channel, $start, $end): array {
                $posts = [];

                foreach ($this->pages($channel, $channel->isInstagram() ? self::INSTAGRAM_FIELDS : self::FACEBOOK_FIELDS, [
                    'since' => $start->getTimestamp(),
                    'until' => $end->getTimestamp(),
                ]) as $page) {
                    foreach ($page as $item) {
                        $publishedAt = CarbonImmutable::parse((string) ($item['timestamp'] ?? $item['created_time'] ?? ''));

                        if ($publishedAt->betweenIncluded($start, $end)) {
                            $posts[] = $this->post($item, $publishedAt);
                        }
                    }
                }

                return $posts;
            },
        );
    }

    /**
     * Forget the lists read earlier, so a post that was just deleted does not come back.
     */
    public function refresh(SocialMediaChannel $channel): void
    {
        Cache::put($this->versionKey($channel), $this->version($channel) + 1);
    }

    /**
     * Current totals of the account. Meta gives no reliable post total for a Page, so its posts are counted.
     *
     * @return array{followers: ?int, following: ?int, posts: ?int}
     */
    public function totals(SocialMediaChannel $channel): array
    {
        $profile = $this->graph->get(
            $channel->external_id,
            ['fields' => $channel->isInstagram() ? 'followers_count,follows_count,media_count' : 'followers_count'],
            $channel->access_token,
        );

        return [
            'followers' => $this->number($profile['followers_count'] ?? null),
            'following' => $this->number($profile['follows_count'] ?? null),
            'posts' => $channel->isInstagram() ? $this->number($profile['media_count'] ?? null) : $this->countPosts($channel),
        ];
    }

    private function countPosts(SocialMediaChannel $channel): int
    {
        $count = 0;

        foreach ($this->pages($channel, 'id') as $page) {
            $count += count($page);
        }

        return $count;
    }

    /**
     * @param  array<string, int>  $query
     * @return iterable<list<array<string, mixed>>>
     */
    private function pages(SocialMediaChannel $channel, string $fields, array $query = []): iterable
    {
        $path = $channel->external_id.($channel->isInstagram() ? '/media' : '/published_posts');
        $after = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->graph->get($path, [
                'fields' => $fields,
                'limit' => self::PAGE_SIZE,
                ...$query,
                ...($after === null ? [] : ['after' => $after]),
            ], $channel->access_token);

            yield array_values(array_filter(is_array($response['data'] ?? null) ? $response['data'] : [], is_array(...)));

            $after = isset($response['paging']['next']) ? ($response['paging']['cursors']['after'] ?? null) : null;

            if (! is_string($after) || $after === '') {
                return;
            }
        }
    }

    /**
     * A Facebook video has its own ID next to the ID of its post, and the CMS may know it by either.
     *
     * @param  array<string, mixed>  $item
     * @return array{ids: list<string>, content: string, publishedAt: string, permalink: ?string, likes: ?int, comments: ?int, format: string}
     */
    private function post(array $item, CarbonImmutable $publishedAt): array
    {
        $attachment = $item['attachments']['data'][0] ?? [];

        return [
            'ids' => array_values(array_filter([(string) ($item['id'] ?? ''), (string) ($attachment['target']['id'] ?? '')])),
            'content' => (string) ($item['caption'] ?? $item['message'] ?? ''),
            'publishedAt' => $publishedAt->toIso8601String(),
            'permalink' => $this->webAddress($item['permalink'] ?? $item['permalink_url'] ?? null),
            'likes' => $this->number($item['like_count'] ?? $item['reactions']['summary']['total_count'] ?? null),
            'comments' => $this->number($item['comments_count'] ?? $item['comments']['summary']['total_count'] ?? null),
            'format' => $this->format($item, (string) ($attachment['media_type'] ?? '')),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function format(array $item, string $attachmentType): string
    {
        if (($item['media_product_type'] ?? null) === 'REELS') {
            return 'Reel';
        }

        return match (strtolower((string) ($item['media_type'] ?? $attachmentType))) {
            'image', 'photo' => 'Image',
            'video' => 'Video',
            'carousel_album', 'album' => isset($item['media_type']) ? 'Carousel' : 'Album',
            'link', 'share' => 'Link',
            '' => 'Text',
            default => 'Other',
        };
    }

    private function webAddress(mixed $address): ?string
    {
        return is_string($address) && str_starts_with($address, 'https://') ? $address : null;
    }

    private function number(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function version(SocialMediaChannel $channel): int
    {
        return (int) Cache::get($this->versionKey($channel), 0);
    }

    private function versionKey(SocialMediaChannel $channel): string
    {
        return "social-media.post-history-version.{$channel->id}";
    }
}
