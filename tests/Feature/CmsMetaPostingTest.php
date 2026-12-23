<?php

namespace Tests\Feature;

use App\Models\SocialMediaAccount;
use App\Models\SocialMediaChannel;
use App\Models\SocialMediaPost;
use App\Models\User;
use App\Services\Meta\MetaMediaStore;
use App\Services\Meta\MetaPostPublisher;
use App\Services\Meta\MetaStatsRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CmsMetaPostingTest extends TestCase
{
    use RefreshDatabase;

    private const GRAPH = 'https://graph.facebook.com/v27.0';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Storage::fake('local');
        Sleep::fake();
        Cache::forever(MetaStatsRecorder::FRESH_KEY, true);
        config([
            'services.social_media.driver' => 'meta',
            'services.meta.app_id' => 'app-1',
            'services.meta.app_secret' => 'app-secret',
            'services.meta.graph_version' => 'v27.0',
            'services.meta.media_url' => 'https://siap.example.com',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', 'Asia/Jakarta'));
    }

    public function test_a_scheduled_post_waits_for_its_time_and_is_then_published_on_facebook(): void
    {
        $this->actingAsCmsUser();
        [$account, $channel] = $this->connectedAccount();
        Http::fake([
            self::GRAPH."/{$channel->external_id}/photos" => Http::sequence()->push(['id' => 'photo-1'])->push(['id' => 'photo-2']),
            self::GRAPH."/{$channel->external_id}/feed" => Http::response(['id' => 'page_post']),
            self::GRAPH.'/page_post*' => Http::response(['permalink_url' => 'https://www.facebook.com/page/posts/1']),
        ]);

        $this->submitPost($account, [
            'type' => 'schedule',
            'scheduled_at' => '2026-12-18T12:00',
            'media' => [UploadedFile::fake()->image('a.png', 1080, 1080), UploadedFile::fake()->image('b.jpg', 1080, 1350)],
        ])->assertRedirect(route('cms.social-media-posts.index', ['month' => '2026-12']))->assertSessionHas('status');

        $post = SocialMediaPost::query()->sole();
        $this->assertSame(SocialMediaPost::STATE_QUEUE, $post->state);
        $this->assertCount(2, Storage::disk('local')->files('social-media'));
        $this->artisan('social-media:publish-due')->assertSuccessful();
        Http::assertNothingSent();

        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:03:00', 'Asia/Jakarta'));
        $this->artisan('social-media:publish-due')->assertSuccessful();
        $this->artisan('social-media:publish-due')->assertSuccessful();

        $post->refresh();
        $this->assertSame(SocialMediaPost::STATE_PUBLISHED, $post->state);
        $this->assertSame('https://www.facebook.com/page/posts/1', $post->permalink);
        $this->assertSame([], Storage::disk('local')->files('social-media'));
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/feed')
            && $request['message'] === 'Promo akhir tahun'
            && $request['attached_media[0]'] === '{"media_fbid":"photo-1"}'
            && $request['attached_media[1]'] === '{"media_fbid":"photo-2"}'
            && $request['appsecret_proof'] === hash_hmac('sha256', 'page-token', 'app-secret')
            && $request->hasHeader('Authorization', 'Bearer page-token'));
    }

    public function test_post_now_is_sent_to_instagram_right_after_the_response(): void
    {
        $this->actingAsCmsUser();
        [$account, $channel] = $this->connectedAccount(isInstagram: true);
        $this->fakeInstagram($channel);

        $this->submitPost($account, ['type' => 'now', 'media' => [UploadedFile::fake()->image('a.jpg', 1080, 1350)]])->assertSessionHas('status');

        $post = SocialMediaPost::query()->sole();
        $this->assertSame(SocialMediaPost::STATE_PUBLISHED, $post->state);
        $this->assertSame('ig-media', $post->platform_post_id);
        $this->assertSame('https://www.instagram.com/p/abc/', $post->permalink);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), "/{$channel->external_id}/media")
            && $request['caption'] === 'Promo akhir tahun'
            && str_starts_with($request['image_url'], "https://siap.example.com/social-media-media/{$post->id}/0?"));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/media_publish') && $request['creation_id'] === 'container-1');
    }

    public function test_several_images_become_an_instagram_carousel_and_a_video_becomes_a_reel(): void
    {
        $channel = SocialMediaChannel::factory()->instagram()->create();
        $carousel = $this->duePost($channel, ['a.jpg', 'b.jpg']);
        $reel = $this->duePost($channel, ['c.mp4']);
        $containerCount = 0;
        Http::fake([
            self::GRAPH."/{$channel->external_id}/media" => function () use (&$containerCount) {
                return Http::response(['id' => 'container-'.(++$containerCount)]);
            },
            self::GRAPH."/{$channel->external_id}/media_publish" => Http::response(['id' => 'ig-media']),
            self::GRAPH.'/container-*' => Http::response(['status_code' => 'FINISHED']),
            self::GRAPH.'/ig-media*' => Http::response(['permalink' => 'https://www.instagram.com/p/abc/']),
        ]);

        $this->publisher()->publish($carousel->id);
        $this->publisher()->publish($reel->id);

        $this->assertSame(SocialMediaPost::STATE_PUBLISHED, $carousel->refresh()->state);
        $this->assertSame(SocialMediaPost::STATE_PUBLISHED, $reel->refresh()->state);
        Http::assertSent(fn (Request $request): bool => ($request['media_type'] ?? null) === 'CAROUSEL' && $request['children'] === 'container-1,container-2');
        Http::assertSent(fn (Request $request): bool => ($request['media_type'] ?? null) === 'REELS' && isset($request['video_url']));
    }

    public function test_a_video_that_instagram_still_prepares_is_published_on_a_later_run(): void
    {
        $channel = SocialMediaChannel::factory()->instagram()->create();
        $post = $this->duePost($channel, ['c.mp4']);
        $status = 'IN_PROGRESS';
        Http::fake([
            self::GRAPH."/{$channel->external_id}/media" => Http::response(['id' => 'container-1']),
            self::GRAPH."/{$channel->external_id}/media_publish" => Http::response(['id' => 'ig-media']),
            self::GRAPH.'/container-1*' => function () use (&$status) {
                return Http::response(['status_code' => $status]);
            },
            self::GRAPH.'/ig-media*' => Http::response([]),
        ]);

        $this->assertSame(0, $this->publisher()->publishDue());
        $this->assertSame(SocialMediaPost::STATE_QUEUE, $post->refresh()->state);

        $status = 'FINISHED';
        $this->assertSame(1, $this->publisher()->publishDue());
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/media')));
    }

    public function test_a_post_is_never_sent_twice_when_meta_does_not_confirm_it(): void
    {
        $post = $this->duePost(SocialMediaChannel::factory()->create());
        $requestCount = 0;
        Http::fake(function () use (&$requestCount) {
            $requestCount++;

            throw new ConnectionException('timed out');
        });

        $this->publisher()->publishDue();
        $this->travel(1)->hours();
        $this->publisher()->publishDue();

        $this->assertSame(SocialMediaPost::STATE_ERROR, $post->refresh()->state);
        $this->assertStringContainsString('did not confirm', $post->error);
        $this->assertSame(1, $requestCount);
    }

    public function test_a_post_left_behind_by_a_stopped_process_is_not_sent_again(): void
    {
        $post = $this->duePost(SocialMediaChannel::factory()->create());
        $post->update(['publishing_at' => now()->subMinutes(20), 'locked_until' => now()->subMinutes(5)]);
        Http::fake();

        $this->publisher()->publishDue();

        $this->assertSame(SocialMediaPost::STATE_ERROR, $post->refresh()->state);
        Http::assertNothingSent();
    }

    public function test_a_post_another_process_is_sending_is_left_alone(): void
    {
        $post = $this->duePost(SocialMediaChannel::factory()->create());
        $post->update(['locked_until' => now()->addMinutes(5)]);
        Http::fake();

        $this->assertFalse($this->publisher()->publish($post->id));
        Http::assertNothingSent();
        $this->assertSame(SocialMediaPost::STATE_QUEUE, $post->refresh()->state);
    }

    public function test_a_rate_limited_post_is_tried_again_and_fails_after_three_attempts(): void
    {
        $post = $this->duePost(SocialMediaChannel::factory()->create());
        Http::fake([self::GRAPH.'/*' => Http::response(['error' => ['code' => 32, 'message' => 'Page request limit reached']], 400)]);

        $this->publisher()->publishDue();
        $this->assertSame(SocialMediaPost::STATE_QUEUE, $post->refresh()->state);
        $this->publisher()->publishDue();
        $this->assertCount(1, Http::recorded());

        foreach ([1, 2] as $retry) {
            $this->travel(6)->minutes();
            $this->publisher()->publishDue();
        }

        $this->assertSame(SocialMediaPost::STATE_ERROR, $post->refresh()->state);
        $this->assertStringContainsString('Page request limit reached', $post->error);
        $this->assertCount(3, Http::recorded());
    }

    public function test_an_expired_connection_marks_the_channel_and_the_post(): void
    {
        $channel = SocialMediaChannel::factory()->create();
        $post = $this->duePost($channel);
        Http::fake([self::GRAPH.'/*' => Http::response(['error' => ['code' => 190, 'message' => 'Session has expired']], 400)]);

        $this->publisher()->publishDue();

        $this->assertTrue($channel->refresh()->needs_reconnect);
        $this->assertSame(SocialMediaPost::STATE_ERROR, $post->refresh()->state);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedInstagramPosts(): array
    {
        return [
            'long caption' => [['content' => str_repeat('a', 2201)], '2,200 characters'],
            'too many hashtags' => [['content' => str_repeat('#promo ', 31)], '30 hashtags'],
            'too tall image' => [['image' => [1080, 1920]], '4:5'],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('refusedInstagramPosts')]
    public function test_posts_instagram_would_reject_are_refused_and_leave_no_files(array $changes, string $expectedMessage): void
    {
        $this->actingAsCmsUser();
        [$account] = $this->connectedAccount(isInstagram: true);
        [$width, $height] = $changes['image'] ?? [1080, 1080];

        $this->submitPost($account, [
            'type' => 'now',
            'content' => $changes['content'] ?? 'Promo',
            'media' => [UploadedFile::fake()->image('a.jpg', $width, $height)],
        ])->assertSessionHas('error', fn (string $message): bool => str_contains($message, $expectedMessage));

        $this->assertDatabaseCount('social_media_posts', 0);
        $this->assertSame([], Storage::disk('local')->files('social-media'));
    }

    public function test_instagram_posts_need_a_public_media_address(): void
    {
        $this->actingAsCmsUser();
        [$account] = $this->connectedAccount(isInstagram: true);
        config(['services.meta.media_url' => 'http://localhost']);

        $this->submitPost($account, ['type' => 'now', 'media' => [UploadedFile::fake()->image('a.jpg', 1080, 1080)]])
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'META_MEDIA_URL'));
        $this->assertDatabaseCount('social_media_posts', 0);
    }

    public function test_media_is_only_served_through_a_valid_signed_link(): void
    {
        $post = $this->duePost(SocialMediaChannel::factory()->instagram()->create(), ['a.jpg']);
        $path = str_replace('https://siap.example.com', '', app(MetaMediaStore::class)->publicUrl($post, 0));

        $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get("/social-media-media/{$post->id}/0")->assertForbidden();
        $this->get(str_replace('/0?', '/1?', $path))->assertForbidden();
        $this->travel(3)->hours();
        $this->get($path)->assertForbidden();
    }

    public function test_a_draft_can_be_scheduled_and_a_failed_post_can_be_sent_again(): void
    {
        $this->actingAsCmsUser();
        $post = SocialMediaPost::factory()->create(['state' => SocialMediaPost::STATE_ERROR, 'attempts' => 3, 'publishing_at' => now(), 'error' => 'Failed']);

        $this->patch(route('cms.social-media-posts.update', ['postId' => $post->id]), ['content' => 'Baru', 'type' => 'schedule', 'scheduled_at' => '2026-12-20T09:00'])
            ->assertSessionHas('status');

        $post->refresh();
        $this->assertSame([SocialMediaPost::STATE_QUEUE, 'Baru', '2026-12-20 09:00', 0, null, null], [
            $post->state, $post->content, $post->publish_at->format('Y-m-d H:i'), $post->attempts, $post->publishing_at, $post->error,
        ]);
    }

    public function test_published_posts_cannot_be_edited_and_posts_being_sent_cannot_be_changed_or_deleted(): void
    {
        $this->actingAsCmsUser();
        $published = SocialMediaPost::factory()->create(['state' => SocialMediaPost::STATE_PUBLISHED]);
        $sending = SocialMediaPost::factory()->create(['locked_until' => now()->addMinutes(5)]);

        foreach ([$published, $sending] as $post) {
            $this->patch(route('cms.social-media-posts.update', ['postId' => $post->id]), ['content' => 'Baru', 'type' => 'now'])->assertSessionHas('error');
        }

        $this->delete(route('cms.social-media-posts.destroy', ['postId' => $sending->id]))->assertSessionHas('error');
        $this->assertDatabaseCount('social_media_posts', 2);
        Http::assertNothingSent();
    }

    public function test_a_published_post_is_deleted_from_the_platform_and_the_cms(): void
    {
        $this->actingAsCmsUser();
        Http::fake(['*' => Http::response(['success' => true])]);

        foreach ([SocialMediaChannel::factory()->create(), SocialMediaChannel::factory()->instagram()->create()] as $channel) {
            $post = $this->publishedPost($channel);

            $this->get(route('cms.social-media-posts.index'))
                ->assertSee('data-delete-url="'.e(route('cms.social-media-posts.destroy', ['postId' => $post->id, 'month' => '2026-12'])).'"', false)
                ->assertSee('this cannot be undone');
            $this->deletePost($post)->assertSessionHas('status', 'The post has been deleted.');
            $this->assertModelMissing($post);
        }

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === self::GRAPH.'/live-post'
            && $request->hasHeader('Authorization', 'Bearer '.$channel->access_token)
            && $request['appsecret_proof'] === hash_hmac('sha256', $channel->access_token, 'app-secret'));
    }

    /**
     * @return array<string, array{array<string, mixed>, int, string}>
     */
    public static function failedDeletions(): array
    {
        return [
            'permission not given' => [['error' => ['code' => 10, 'message' => 'Requires permission']], 403, 'has not allowed the CMS to delete posts. Click Add Social Media in the Hub'],
            'expired connection' => [['error' => ['code' => 190, 'message' => 'Expired']], 400, 'no longer valid'],
            'unclear outcome' => [['error' => ['code' => 1, 'message' => 'Unknown']], 500, 'did not confirm whether this post was deleted'],
            'refused' => [['success' => false], 200, 'did not delete this post'],
        ];
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('failedDeletions')]
    public function test_a_post_stays_in_the_cms_when_the_platform_did_not_delete_it(array $answer, int $status, string $expectedMessage): void
    {
        $this->actingAsCmsUser();
        $post = $this->publishedPost(SocialMediaChannel::factory()->instagram()->create());
        Http::fake(['*' => Http::response($answer, $status)]);

        $this->deletePost($post);

        $this->assertStringContainsString($expectedMessage, (string) session('error'));
        $this->assertModelExists($post);
        $this->assertSame(($answer['error']['code'] ?? null) === 190, $post->channel->refresh()->needs_reconnect);
    }

    public function test_a_post_already_deleted_on_the_platform_can_be_removed_but_a_hidden_one_cannot(): void
    {
        $this->actingAsCmsUser();
        $channel = SocialMediaChannel::factory()->create();
        $post = $this->publishedPost($channel);
        $missing = ['error' => ['code' => 100, 'error_subcode' => 33, 'message' => 'Object does not exist']];
        $isPostReadable = true;
        Http::fake(function (Request $request) use ($channel, $missing, &$isPostReadable) {
            $isReadable = $request->method() === 'GET' && ($isPostReadable || str_contains($request->url(), "/{$channel->external_id}?"));

            return $isReadable ? Http::response(['id' => 'x']) : Http::response($missing, 400);
        });

        $this->deletePost($post)->assertSessionHas('error');
        $this->assertModelExists($post);

        $isPostReadable = false;
        $this->deletePost($post)->assertSessionHas('status');
        $this->assertModelMissing($post);
    }

    public function test_deleting_a_post_keeps_media_another_post_still_needs(): void
    {
        $this->actingAsCmsUser();
        $first = $this->duePost(SocialMediaChannel::factory()->create(), ['a.jpg']);
        $second = SocialMediaPost::factory()->create(['media' => $first->media]);

        $this->delete(route('cms.social-media-posts.destroy', ['postId' => $first->id]))->assertSessionHas('status');
        $this->assertCount(1, Storage::disk('local')->files('social-media'));
        $this->delete(route('cms.social-media-posts.destroy', ['postId' => $second->id]))->assertSessionHas('status');
        $this->assertCount(0, Storage::disk('local')->files('social-media'));
    }

    public function test_pages_show_posts_and_statistics_without_postiz(): void
    {
        $this->actingAsCmsUser();
        [$account, $channel] = $this->connectedAccount(isInstagram: true);
        $published = SocialMediaPost::factory()->for($channel, 'channel')->create(['state' => SocialMediaPost::STATE_PUBLISHED, 'platform_post_id' => 'ig-media']);
        $scheduled = SocialMediaPost::factory()->for($channel, 'channel')->create(['publish_at' => now()->addDay()]);
        Http::fake([
            self::GRAPH.'/ig-media/insights*' => Http::response(['data' => [
                ['name' => 'views', 'values' => [['value' => 120]]],
                ['name' => 'likes', 'values' => [['value' => 7]]],
            ]]),
            self::GRAPH."/{$channel->external_id}/insights*" => Http::response(['data' => [['name' => 'views', 'total_value' => ['value' => 10]]]]),
            self::GRAPH."/{$channel->external_id}/media*" => Http::response(['data' => []]),
        ]);

        $this->get(route('cms.social-media-posts.index'))->assertOk()
            ->assertSee(route('cms.social-media-posts.update', ['postId' => $scheduled->id]), false)
            ->assertDontSee('data-edit-url="'.route('cms.social-media-posts.update', ['postId' => $published->id]).'"', false)
            ->assertDontSee('through Postiz');
        $this->get(route('cms.social-media-posts.create'))->assertOk()->assertSee($account->account_name)->assertDontSee('through Postiz');
        $this->get(route('cms.social-media-hub.index'))->assertOk()->assertSee('Auto Posting (Meta)');
        $this->get(route('cms.social-media.edit', $account))->assertOk();
        $this->get(route('cms.social-media-posts.insights', ['postId' => $published->id]))->assertOk()
            ->assertJsonPath('metrics', [['label' => 'Views', 'value' => '120'], ['label' => 'Likes', 'value' => '7']]);
        $this->get(route('cms.social-media-hub.analytics', ['socialMediaAccount' => $account, 'days' => 90]))->assertOk()
            ->assertViewHas('metrics', [['label' => 'Views', 'value' => 30]]);
    }

    public function test_the_scheduler_only_sends_posts_with_the_meta_driver(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'social-media:publish-due'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app));
        config(['services.social_media.driver' => 'postiz']);
        $this->assertFalse($event->filtersPass($this->app));
    }

    public function test_the_access_token_is_stored_encrypted(): void
    {
        $channel = SocialMediaChannel::factory()->create(['access_token' => 'very-secret']);

        $this->assertStringNotContainsString('very-secret', (string) DB::table('social_media_channels')->value('access_token'));
        $this->assertSame('very-secret', $channel->refresh()->access_token);
        $this->assertArrayNotHasKey('access_token', $channel->toArray());
    }

    private function publishedPost(SocialMediaChannel $channel): SocialMediaPost
    {
        return SocialMediaPost::factory()->for($channel, 'channel')->create([
            'state' => SocialMediaPost::STATE_PUBLISHED,
            'platform_post_id' => 'live-post',
            'publish_at' => now()->subHour(),
        ]);
    }

    private function deletePost(SocialMediaPost $post): TestResponse
    {
        return $this->delete(route('cms.social-media-posts.destroy', ['postId' => $post->id]));
    }

    private function actingAsCmsUser(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-cms'])->create());
    }

    private function publisher(): MetaPostPublisher
    {
        return app(MetaPostPublisher::class);
    }

    /**
     * @return array{SocialMediaAccount, SocialMediaChannel}
     */
    private function connectedAccount(bool $isInstagram = false): array
    {
        $channel = $isInstagram ? SocialMediaChannel::factory()->instagram()->create() : SocialMediaChannel::factory()->create();

        return [SocialMediaAccount::factory()->create(['platform' => $channel->platform, 'postiz_integration_id' => $channel->id]), $channel];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function submitPost(SocialMediaAccount $account, array $data): TestResponse
    {
        return $this->post(route('cms.social-media-posts.store'), ['account_ids' => [$account->id], 'content' => 'Promo akhir tahun', ...$data]);
    }

    /**
     * @param  list<string>  $files
     */
    private function duePost(SocialMediaChannel $channel, array $files = []): SocialMediaPost
    {
        $store = app(MetaMediaStore::class);

        return SocialMediaPost::factory()->for($channel, 'channel')->create([
            'media' => array_map(fn (string $name): array => $store->describe($store->store(
                str_ends_with($name, '.mp4') ? UploadedFile::fake()->create($name, 10, 'video/mp4') : UploadedFile::fake()->image($name, 1080, 1080),
            )), $files),
        ]);
    }

    private function fakeInstagram(SocialMediaChannel $channel): void
    {
        Http::fake([
            self::GRAPH."/{$channel->external_id}/media" => Http::response(['id' => 'container-1']),
            self::GRAPH."/{$channel->external_id}/media_publish" => Http::response(['id' => 'ig-media']),
            self::GRAPH.'/container-1*' => Http::response(['status_code' => 'FINISHED']),
            self::GRAPH.'/ig-media*' => Http::response(['permalink' => 'https://www.instagram.com/p/abc/']),
        ]);
    }
}
