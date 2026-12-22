<?php

namespace App\Services\Postiz;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Builds the body of a Postiz "create post" request, with the settings each provider requires.
 */
class PostizPostPayload
{
    public const TYPE_NOW = 'now';

    public const TYPE_SCHEDULE = 'schedule';

    public const TYPE_DRAFT = 'draft';

    /**
     * @param  list<array{id: string, identifier: string}>  $channels  Postiz channels to publish to
     * @param  list<array{id: string, path: string}>  $media  Files already uploaded to Postiz
     * @return array{type: string, date: string, shortLink: bool, tags: list<mixed>, posts: list<array<string, mixed>>}
     */
    public static function make(string $type, CarbonInterface $date, string $content, array $channels, array $media = []): array
    {
        return [
            'type' => $type,
            'date' => PostizClient::formatDate($date),
            'shortLink' => false,
            'tags' => [],
            'posts' => array_map(fn (array $channel): array => [
                'integration' => ['id' => $channel['id']],
                'value' => [[
                    'content' => $content,
                    'image' => $media,
                ]],
                'settings' => self::settings($channel['identifier'], $content),
            ], $channels),
        ];
    }

    /**
     * Provider settings with safe defaults, since Postiz rejects a post that misses a provider's required keys.
     *
     * @return array<string, mixed>
     */
    public static function settings(string $identifier, string $content): array
    {
        return match ($identifier) {
            'instagram', 'instagram-standalone' => ['__type' => $identifier, 'post_type' => 'post'],
            'x' => ['__type' => 'x', 'who_can_reply_post' => 'everyone'],
            'youtube' => ['__type' => 'youtube', 'title' => self::youtubeTitle($content), 'type' => 'public'],
            'tiktok' => [
                '__type' => 'tiktok',
                'privacy_level' => 'PUBLIC_TO_EVERYONE',
                'duet' => false,
                'stitch' => false,
                'comment' => true,
                'autoAddMusic' => 'no',
                'brand_content_toggle' => false,
                'brand_organic_toggle' => false,
                'content_posting_method' => 'DIRECT_POST',
            ],
            default => ['__type' => $identifier],
        };
    }

    /**
     * YouTube needs a 2–100 character title, taken from the first line of the caption.
     */
    private static function youtubeTitle(string $content): string
    {
        $firstLine = Str::of($content)->trim()->explode("\n")->first() ?? '';
        $title = Str::limit(trim((string) $firstLine), 100, '');

        return mb_strlen($title) >= 2 ? $title : 'Video';
    }
}
