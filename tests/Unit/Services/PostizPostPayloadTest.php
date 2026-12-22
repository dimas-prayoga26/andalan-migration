<?php

namespace Tests\Unit\Services;

use App\Services\Postiz\PostizPostPayload;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PostizPostPayloadTest extends TestCase
{
    public function test_it_builds_one_post_per_channel_with_the_shared_caption_and_media(): void
    {
        $media = [['id' => 'media-1', 'path' => 'https://postiz.test/uploads/photo.jpg']];

        $payload = PostizPostPayload::make(
            PostizPostPayload::TYPE_SCHEDULE,
            CarbonImmutable::parse('2026-12-20 10:30:00', 'Asia/Jakarta'),
            'Promo akhir tahun',
            [
                ['id' => 'channel-ig', 'identifier' => 'instagram'],
                ['id' => 'channel-fb', 'identifier' => 'facebook'],
            ],
            $media,
        );

        $this->assertSame([
            'type' => 'schedule',
            'date' => '2026-12-20T03:30:00.000Z',
            'shortLink' => false,
            'tags' => [],
            'posts' => [
                [
                    'integration' => ['id' => 'channel-ig'],
                    'value' => [['content' => 'Promo akhir tahun', 'image' => $media]],
                    'settings' => ['__type' => 'instagram', 'post_type' => 'post'],
                ],
                [
                    'integration' => ['id' => 'channel-fb'],
                    'value' => [['content' => 'Promo akhir tahun', 'image' => $media]],
                    'settings' => ['__type' => 'facebook'],
                ],
            ],
        ], $payload);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function providerSettings(): array
    {
        return [
            'instagram with facebook login' => ['instagram', ['__type' => 'instagram', 'post_type' => 'post']],
            'standalone instagram' => ['instagram-standalone', ['__type' => 'instagram-standalone', 'post_type' => 'post']],
            'x' => ['x', ['__type' => 'x', 'who_can_reply_post' => 'everyone']],
            'tiktok' => ['tiktok', [
                '__type' => 'tiktok',
                'privacy_level' => 'PUBLIC_TO_EVERYONE',
                'duet' => false,
                'stitch' => false,
                'comment' => true,
                'autoAddMusic' => 'no',
                'brand_content_toggle' => false,
                'brand_organic_toggle' => false,
                'content_posting_method' => 'DIRECT_POST',
            ]],
            'threads' => ['threads', ['__type' => 'threads']],
            'linkedin page' => ['linkedin-page', ['__type' => 'linkedin-page']],
        ];
    }

    /**
     * @param  array<string, mixed>  $expectedSettings
     */
    #[DataProvider('providerSettings')]
    public function test_each_provider_gets_its_required_settings(string $identifier, array $expectedSettings): void
    {
        $this->assertSame($expectedSettings, PostizPostPayload::settings($identifier, 'Caption'));
    }

    public function test_youtube_title_comes_from_the_first_caption_line(): void
    {
        $settings = PostizPostPayload::settings('youtube', "  Behind the scenes\nSecond line");

        $this->assertSame(['__type' => 'youtube', 'title' => 'Behind the scenes', 'type' => 'public'], $settings);
    }

    public function test_youtube_title_is_limited_to_one_hundred_characters(): void
    {
        $settings = PostizPostPayload::settings('youtube', str_repeat('a', 150));

        $this->assertSame(str_repeat('a', 100), $settings['title']);
    }

    public function test_youtube_title_falls_back_when_the_caption_is_too_short(): void
    {
        $this->assertSame('Video', PostizPostPayload::settings('youtube', 'a')['title']);
    }
}
