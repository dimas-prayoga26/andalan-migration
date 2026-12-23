<?php

namespace Tests\Feature;

use App\Models\SocialMediaAccount;
use App\Models\SocialMediaChannel;
use App\Models\SocialMediaChannelStat;
use App\Models\SocialMediaPost;
use App\Models\User;
use App\Services\Meta\MetaStatsRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CmsSocialMediaStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private const GRAPH = 'https://graph.facebook.com/v27.0';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'services.social_media.driver' => 'meta',
            'services.meta.app_id' => 'app-1',
            'services.meta.app_secret' => 'app-secret',
            'services.meta.graph_version' => 'v27.0',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', 'Asia/Jakarta'));
    }

    public function test_totals_are_recorded_once_an_hour_and_shown_in_the_hub_and_account_list(): void
    {
        $this->actingAsCmsUser();
        [, $instagram] = $this->connectedAccount(isInstagram: true);
        [, $page] = $this->connectedAccount();
        Http::fake([
            self::GRAPH."/{$instagram->external_id}?*" => Http::response(['followers_count' => 2215, 'follows_count' => 113, 'media_count' => 369]),
            self::GRAPH."/{$page->external_id}?*" => Http::response(['followers_count' => 129]),
            self::GRAPH."/{$page->external_id}/published_posts*" => fn (Request $request) => str_contains($request->url(), 'after=next')
                ? Http::response(['data' => [['id' => '3']]])
                : Http::response(['data' => [['id' => '1'], ['id' => '2']], 'paging' => ['next' => 'https://graph.facebook.com/next', 'cursors' => ['after' => 'next']]]),
        ]);

        $this->artisan('social-media:publish-due')->assertSuccessful();
        $this->artisan('social-media:publish-due')->assertSuccessful();

        Http::assertSentCount(4);
        $this->assertSame([2215, 113, 369], array_values($instagram->latestStat->only(['followers', 'following', 'posts'])));
        $this->assertSame([129, null, 3], array_values($page->latestStat->only(['followers', 'following', 'posts'])));
        $this->get(route('cms.social-media-hub.index'))->assertOk()->assertSeeInOrder(['Followers', '2,215', 'Following', '113', 'Posts', '369']);
        $rows = $this->getJson(route('cms.social-media.datatable'))->assertOk()->assertJsonFragment(['stats' => ['followers' => 129, 'following' => null, 'posts' => 3]])->json('data');
        $this->assertArrayNotHasKey('channel', $rows[0]);

        $this->travel(61)->minutes();
        $this->artisan('social-media:publish-due')->assertSuccessful();
        $this->assertSame(2, SocialMediaChannelStat::query()->count());
        $this->travel(1)->days();
        $this->artisan('social-media:publish-due')->assertSuccessful();
        $this->assertSame(4, SocialMediaChannelStat::query()->count());
    }

    public function test_one_failing_account_does_not_stop_the_others(): void
    {
        [, $broken] = $this->connectedAccount(isInstagram: true);
        [, $working] = $this->connectedAccount(isInstagram: true);
        Http::fake([
            self::GRAPH."/{$broken->external_id}?*" => Http::response(['error' => ['code' => 190, 'message' => 'Expired']], 400),
            self::GRAPH."/{$working->external_id}?*" => Http::response(['followers_count' => 5, 'follows_count' => 6, 'media_count' => 7]),
        ]);

        $this->artisan('social-media:publish-due')->assertSuccessful();

        $this->assertNull($broken->latestStat);
        $this->assertTrue($broken->refresh()->needs_reconnect);
        $this->assertSame(5, $working->latestStat->followers);
    }

    public function test_the_post_list_includes_posts_made_outside_the_cms_once_and_without_delete(): void
    {
        $this->actingAsCmsUser();
        [$account, $channel] = $this->connectedAccount();
        SocialMediaPost::factory()->for($channel, 'channel')->create([
            'state' => SocialMediaPost::STATE_PUBLISHED,
            'platform_post_id' => 'video-1',
            'content' => 'Made in the CMS',
            'publish_at' => '2026-11-10 10:00:00',
        ]);
        Http::fake([self::GRAPH."/{$channel->external_id}/published_posts*" => Http::response(['data' => [
            ['id' => 'post-2', 'message' => 'Made on the phone', 'created_time' => '2026-11-26T11:51:03+0000', 'permalink_url' => 'https://www.facebook.com/2', 'reactions' => ['summary' => ['total_count' => 49]], 'comments' => ['summary' => ['total_count' => 3]]],
            ['id' => 'post-1', 'message' => 'Same video on Facebook', 'created_time' => '2026-11-10T03:00:00+0000', 'attachments' => ['data' => [['media_type' => 'video', 'target' => ['id' => 'video-1']]]]],
        ]])]);

        $page = $this->get(route('cms.social-media-posts.index', ['month' => '2026-11', 'account' => $account->id]))->assertOk()
            ->assertViewHas('totalPosts', 2)
            ->assertSeeInOrder(['26 Nov 2026 18:51', 'Made on the phone', 'Made outside the CMS', '49', '3', 'Made in the CMS'])
            ->assertDontSee('Same video on Facebook');
        $this->assertSame(1, substr_count($page->getContent(), 'data-delete-url="'));

        $this->get(route('cms.social-media-posts.index', ['month' => '2027-01']))->assertOk()->assertViewHas('totalPosts', 0);
        Http::assertSentCount(1);
    }

    public function test_a_failure_to_read_older_posts_keeps_the_cms_posts_visible(): void
    {
        $this->actingAsCmsUser();
        [$account, $channel] = $this->connectedAccount(isInstagram: true);
        SocialMediaPost::factory()->for($channel, 'channel')->create(['content' => 'Still visible', 'publish_at' => now()]);
        Http::fake([self::GRAPH."/{$channel->external_id}/media*" => Http::response(['error' => ['code' => 2, 'message' => 'Down']], 500)]);

        $this->get(route('cms.social-media-posts.index'))->assertOk()
            ->assertSee('Still visible')
            ->assertSee("Older posts of {$account->account_name} could not be loaded.");
    }

    public function test_a_deleted_post_does_not_come_back_from_the_cached_list(): void
    {
        $this->actingAsCmsUser();
        [, $channel] = $this->connectedAccount(isInstagram: true);
        $post = SocialMediaPost::factory()->for($channel, 'channel')->create(['state' => SocialMediaPost::STATE_PUBLISHED, 'platform_post_id' => 'live', 'publish_at' => now()]);
        Http::fake([
            self::GRAPH."/{$channel->external_id}/media*" => Http::sequence()
                ->push(['data' => [['id' => 'live', 'timestamp' => now()->toIso8601String(), 'media_type' => 'IMAGE']]])
                ->push(['data' => []]),
            self::GRAPH.'/live*' => Http::response(['success' => true]),
        ]);

        $this->get(route('cms.social-media-posts.index'))->assertViewHas('totalPosts', 1);
        $this->delete(route('cms.social-media-posts.destroy', ['postId' => $post->id]))->assertSessionHas('status');
        $this->get(route('cms.social-media-posts.index'))->assertViewHas('totalPosts', 0);
    }

    public function test_charts_cover_posts_followers_following_and_reach(): void
    {
        $this->actingAsCmsUser();
        [$account, $channel] = $this->connectedAccount(isInstagram: true);
        SocialMediaChannelStat::query()->create(['channel_id' => $channel->id, 'recorded_on' => '2026-12-17', 'followers' => 2210, 'following' => 112, 'posts' => 368]);
        SocialMediaChannelStat::query()->create(['channel_id' => $channel->id, 'recorded_on' => '2026-12-18', 'followers' => 2215, 'following' => 113, 'posts' => 369]);
        Http::fake([
            self::GRAPH."/{$channel->external_id}/media*" => Http::response(['data' => [
                ['id' => '1', 'timestamp' => '2026-12-15T09:00:00+0000', 'media_type' => 'IMAGE', 'like_count' => 40, 'comments_count' => 2],
                ['id' => '2', 'timestamp' => '2026-12-01T09:00:00+0000', 'media_type' => 'VIDEO', 'media_product_type' => 'REELS', 'like_count' => 61, 'comments_count' => 0],
                ['id' => '3', 'timestamp' => '2026-10-31T18:00:00+0000', 'media_type' => 'IMAGE', 'comments_count' => 4],
            ]]),
            self::GRAPH."/{$channel->external_id}/insights*" => fn (Request $request) => Http::response(['data' => [['values' => [
                ['value' => $request['metric'] === 'reach' ? 39 : 1, 'end_time' => '2026-12-17T08:00:00+0000'],
            ]]]]),
        ]);

        $charts = $this->getJson(route('cms.social-media-hub.charts', ['socialMediaAccount' => $account, 'days' => 30]))->assertOk()->assertJsonPath('errors', [])->json('charts');
        $points = collect($charts)->mapWithKeys(fn (array $chart): array => [$chart['id'] => collect($chart['points'])->pluck('value', 'label')->all()]);

        $this->assertSame(['posts', 'followers', 'following', 'new-followers', 'audience', 'interactions', 'formats'], $points->keys()->all());
        $this->assertCount(12, $points['posts']);
        $this->assertSame([0, 1, 2], [$points['posts']['Oct 2026'], $points['posts']['Nov 2026'], $points['posts']['Dec 2026']]);
        $this->assertEquals(['Nov 2026' => 4, 'Dec 2026' => 51.5], $points['interactions']);
        $this->assertEquals(['Reel' => 61, 'Image' => 23], $points['formats']);
        $this->assertSame(['17 Dec 2026' => 2210, '18 Dec 2026' => 2215], $points['followers']);
        $this->assertSame(['17 Dec 2026' => 112, '18 Dec 2026' => 113], $points['following']);
        $this->assertSame(['16 Dec 2026' => 1], $points['new-followers']);
        $this->assertSame(['16 Dec 2026' => 39], $points['audience']);
    }

    public function test_facebook_charts_use_its_own_follower_history_and_report_failures(): void
    {
        $this->actingAsCmsUser();
        [$account, $channel] = $this->connectedAccount();
        Http::fake([
            self::GRAPH."/{$channel->external_id}/published_posts*" => Http::response(['error' => ['code' => 2, 'message' => 'Down']], 500),
            self::GRAPH."/{$channel->external_id}/insights*" => Http::response(['data' => [['values' => [['value' => 129, 'end_time' => '2026-12-17T08:00:00+0000']]]]]),
        ]);

        $response = $this->getJson(route('cms.social-media-hub.charts', $account))->assertOk()->assertJsonCount(1, 'errors');

        $this->assertSame(['followers', 'new-followers', 'audience'], collect($response->json('charts'))->pluck('id')->all());
    }

    public function test_charts_need_a_connected_channel_and_the_cms_permission(): void
    {
        [$account] = $this->connectedAccount();
        $this->actingAs(User::factory()->activeEmployee()->create());
        $this->getJson(route('cms.social-media-hub.charts', $account))->assertForbidden();

        $this->actingAsCmsUser();
        $this->getJson(route('cms.social-media-hub.charts', SocialMediaAccount::factory()->create()))->assertNotFound();
    }

    public function test_charts_are_not_available_with_postiz(): void
    {
        config(['services.social_media.driver' => 'postiz']);
        $this->actingAsCmsUser();
        [$account] = $this->connectedAccount();

        $this->getJson(route('cms.social-media-hub.charts', $account))->assertNotFound();
    }

    public function test_connecting_an_account_lets_the_next_run_record_right_away(): void
    {
        Cache::put(MetaStatsRecorder::FRESH_KEY, true, 3600);

        MetaStatsRecorder::requestRefresh();

        $this->assertFalse(Cache::has(MetaStatsRecorder::FRESH_KEY));
    }

    private function actingAsCmsUser(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-cms'])->create());
    }

    /**
     * @return array{SocialMediaAccount, SocialMediaChannel}
     */
    private function connectedAccount(bool $isInstagram = false): array
    {
        $channel = $isInstagram ? SocialMediaChannel::factory()->instagram()->create() : SocialMediaChannel::factory()->create();

        return [SocialMediaAccount::factory()->create(['platform' => $channel->platform, 'postiz_integration_id' => $channel->id]), $channel];
    }
}
