<?php

namespace Tests\Feature\Services;

use App\Services\Postiz\PostizClient;
use App\Services\Postiz\PostizException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PostizClientTest extends TestCase
{
    private const API_URL = 'https://postiz.test/api/public/v1';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'services.postiz.url' => self::API_URL.'/',
            'services.postiz.key' => 'secret-key',
        ]);
    }

    public function test_it_needs_both_the_url_and_the_key(): void
    {
        $this->assertTrue((new PostizClient)->isConfigured());

        config(['services.postiz.key' => '']);
        $client = new PostizClient;

        $this->assertFalse($client->isConfigured());
        $this->expectException(PostizException::class);
        $this->expectExceptionMessage('Postiz is not configured yet.');

        $client->integrations();
    }

    public function test_integrations_are_requested_with_the_api_key_and_normalised(): void
    {
        Http::fake([self::API_URL.'/integrations' => Http::response([
            ['id' => 'channel-1', 'name' => 'Karpet IG', 'identifier' => 'instagram', 'picture' => 'https://cdn.test/karpet.png', 'disabled' => false, 'profile' => 'karpet.id'],
            ['id' => 'channel-2', 'name' => 'Old X', 'identifier' => 'x', 'picture' => 'javascript:alert(1)', 'disabled' => true],
            ['name' => 'Missing id'],
        ])]);

        $this->assertSame([
            ['id' => 'channel-1', 'name' => 'Karpet IG', 'identifier' => 'instagram', 'picture' => 'https://cdn.test/karpet.png', 'profile' => 'karpet.id', 'disabled' => false],
            ['id' => 'channel-2', 'name' => 'Old X', 'identifier' => 'x', 'picture' => null, 'profile' => null, 'disabled' => true],
        ], (new PostizClient)->integrations());

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === self::API_URL.'/integrations'
            && $request->hasHeader('Authorization', 'secret-key'));
    }

    public function test_posts_are_requested_for_the_utc_range_and_normalised(): void
    {
        Http::fake([self::API_URL.'/posts*' => Http::response(['posts' => [
            [
                'id' => 'post-1',
                'content' => '<p>Halo</p>',
                'publishDate' => '2026-12-20T03:00:00.000Z',
                'state' => 'queue',
                'releaseURL' => '',
                'integration' => ['id' => 'channel-1', 'providerIdentifier' => 'instagram', 'name' => 'Karpet IG', 'picture' => null],
            ],
            [
                'id' => 'post-2',
                'content' => 'Published',
                'publishDate' => '2026-12-02T03:00:00.000Z',
                'state' => 'PUBLISHED',
                'releaseURL' => 'https://www.instagram.com/p/abc',
                'error' => null,
                'integration' => ['id' => 'channel-1', 'providerIdentifier' => 'instagram', 'name' => 'Karpet IG'],
            ],
        ]])]);

        $posts = (new PostizClient)->posts(
            CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Jakarta'),
            CarbonImmutable::parse('2026-12-31 23:59:59', 'Asia/Jakarta'),
        );

        $this->assertSame('QUEUE', $posts[0]['state']);
        $this->assertNull($posts[0]['releaseUrl']);
        $this->assertSame(['id' => 'channel-1', 'name' => 'Karpet IG', 'identifier' => 'instagram', 'picture' => null], $posts[0]['integration']);
        $this->assertSame('https://www.instagram.com/p/abc', $posts[1]['releaseUrl']);
        Http::assertSent(fn (Request $request): bool => $request->data() === [
            'startDate' => '2026-11-30T17:00:00.000Z',
            'endDate' => '2026-12-31T16:59:59.000Z',
        ]);
    }

    public function test_create_post_sends_the_payload_and_returns_the_new_post_ids(): void
    {
        Http::fake([self::API_URL.'/posts' => Http::response([
            ['postId' => 'post-1', 'integration' => 'channel-1'],
            ['postId' => 'post-2', 'integration' => 'channel-2'],
        ])]);
        $payload = ['type' => 'now', 'date' => '2026-12-18T03:00:00.000Z', 'shortLink' => false, 'tags' => [], 'posts' => []];

        $this->assertSame(['post-1', 'post-2'], (new PostizClient)->createPost($payload));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->data() === $payload);
    }

    public function test_delete_post_calls_the_delete_endpoint(): void
    {
        Http::fake([self::API_URL.'/posts/post-1' => Http::response(['id' => 'post-1'])]);

        (new PostizClient)->deletePost('post-1');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === self::API_URL.'/posts/post-1');
    }

    public function test_delete_integration_calls_the_channel_delete_endpoint(): void
    {
        Http::fake([self::API_URL.'/integrations/channel%2F1' => Http::response(['id' => 'channel/1'])]);

        (new PostizClient)->deleteIntegration('channel/1');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === self::API_URL.'/integrations/channel%2F1'
            && $request->hasHeader('Authorization', 'secret-key'));
    }

    public function test_a_failed_channel_delete_is_reported(): void
    {
        Http::fake([self::API_URL.'/integrations/channel-1' => Http::response(['message' => 'Internal server error'], 500)]);

        $this->expectException(PostizException::class);

        (new PostizClient)->deleteIntegration('channel-1');
    }

    public function test_upload_sends_the_file_as_multipart(): void
    {
        Http::fake([self::API_URL.'/upload' => Http::response([
            'id' => 'media-1',
            'name' => 'photo.jpg',
            'path' => 'https://postiz.test/uploads/photo.jpg',
            'status' => 'ready',
        ])]);

        $media = (new PostizClient)->upload(UploadedFile::fake()->image('photo.jpg'));

        $this->assertSame(['id' => 'media-1', 'path' => 'https://postiz.test/uploads/photo.jpg'], $media);
        Http::assertSent(fn (Request $request): bool => $request->isMultipart() && $request->hasFile('file', null, 'photo.jpg'));
    }

    public function test_upload_without_a_media_path_is_rejected(): void
    {
        Http::fake([self::API_URL.'/upload' => Http::response(['id' => 'media-1'])]);

        $this->expectException(PostizException::class);
        $this->expectExceptionMessage('Postiz returned a response the CMS could not read.');

        (new PostizClient)->upload(UploadedFile::fake()->image('photo.jpg'));
    }

    public function test_analytics_totals_each_metric(): void
    {
        Http::fake([self::API_URL.'/analytics/channel-1*' => Http::response([
            ['label' => 'Followers', 'data' => [['total' => 5, 'date' => '2026-12-01'], ['total' => '7', 'date' => '2026-12-02']], 'percentageChange' => 12.5],
            ['label' => 'Engagement Rate', 'average' => true, 'data' => [['total' => 2], ['total' => 3]], 'percentageChange' => -3],
            ['label' => 'Reach', 'total' => 1200, 'data' => []],
            ['label' => 'Impressions', 'data' => [['total' => 'n/a']]],
            ['data' => [['total' => 1]]],
        ])]);

        $this->assertSame([
            ['label' => 'Followers', 'value' => 12],
            ['label' => 'Engagement Rate', 'value' => 2.5],
            ['label' => 'Reach', 'value' => 1200],
            ['label' => 'Impressions', 'value' => null],
        ], (new PostizClient)->analytics('channel-1', 30));

        Http::assertSent(fn (Request $request): bool => $request->data() === ['date' => 30]
            && str_starts_with($request->url(), self::API_URL.'/analytics/channel-1?'));
    }

    public function test_post_analytics_keeps_the_highest_figure_of_a_repeated_metric(): void
    {
        Http::fake([self::API_URL.'/analytics/post/post-1*' => Http::response([
            ['label' => 'Impressions', 'percentageChange' => 0, 'data' => [['total' => '40', 'date' => '2026-12-21']], 'total' => '40'],
            ['label' => 'Reactions', 'percentageChange' => 0, 'data' => [['total' => '0', 'date' => '2026-12-21']], 'total' => '0'],
            ['label' => 'Impressions', 'percentageChange' => 0, 'data' => [['total' => '15', 'date' => '2026-12-21']], 'total' => '15'],
        ])]);

        $this->assertSame([
            ['label' => 'Impressions', 'value' => 40],
            ['label' => 'Reactions', 'value' => 0],
        ], (new PostizClient)->postAnalytics('post-1'));
    }

    public function test_post_analytics_is_empty_when_postiz_lost_track_of_the_post(): void
    {
        Http::fake([self::API_URL.'/analytics/post/post-1*' => Http::response(['missing' => true])]);

        $this->assertSame([], (new PostizClient)->postAnalytics('post-1'));
    }

    public function test_metric_figures_are_formatted_for_the_cms(): void
    {
        $this->assertSame('1.200', PostizClient::formatMetric(1200));
        $this->assertSame('3', PostizClient::formatMetric(3.0));
        $this->assertSame('2,50', PostizClient::formatMetric(2.5));
        $this->assertSame('-', PostizClient::formatMetric(null));
    }

    public function test_a_rejected_api_key_has_a_clear_message(): void
    {
        Http::fake([self::API_URL.'/integrations' => Http::response(['message' => 'Unauthorized'], 401)]);

        $this->expectException(PostizException::class);
        $this->expectExceptionMessage('Postiz rejected the API key. Check POSTIZ_API_KEY. Unauthorized');

        (new PostizClient)->integrations();
    }

    public function test_validation_errors_from_postiz_are_passed_on(): void
    {
        Http::fake([self::API_URL.'/posts' => Http::response(['message' => ['content should not be empty', 42]], 400)]);

        $this->expectException(PostizException::class);
        $this->expectExceptionMessage('Postiz returned an error (HTTP 400). content should not be empty');

        (new PostizClient)->createPost([]);
    }

    public function test_an_unreachable_server_has_a_clear_message(): void
    {
        Http::fake([self::API_URL.'/*' => Http::failedConnection()]);

        $this->expectException(PostizException::class);
        $this->expectExceptionMessage('Postiz could not be reached.');

        (new PostizClient)->integrations();
    }

    public function test_an_unreadable_response_is_rejected(): void
    {
        Http::fake([self::API_URL.'/integrations' => Http::response('not json')]);

        $this->expectException(PostizException::class);
        $this->expectExceptionMessage('Postiz returned a response the CMS could not read.');

        (new PostizClient)->integrations();
    }
}
