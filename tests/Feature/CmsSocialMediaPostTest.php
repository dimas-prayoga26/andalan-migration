<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\SocialMediaAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CmsSocialMediaPostTest extends TestCase
{
    use RefreshDatabase;

    private const API_URL = 'https://postiz.test/api/public/v1';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'services.postiz.url' => self::API_URL,
            'services.postiz.key' => 'secret-key',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', 'Asia/Jakarta'));
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('cms.social-media-posts.index'))->assertRedirect(route('login'));
    }

    public function test_post_pages_are_forbidden_without_the_cms_permission(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-settings'])->create());

        $this->get(route('cms.social-media-posts.index'))->assertForbidden();
        $this->get(route('cms.social-media-posts.create'))->assertForbidden();
        $this->post(route('cms.social-media-posts.store'), [])->assertForbidden();
        $this->delete(route('cms.social-media-posts.destroy', ['postId' => 'post-1']))->assertForbidden();
        $this->get(route('cms.social-media-posts.insights', ['postId' => 'post-1']))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_index_explains_when_postiz_is_not_configured(): void
    {
        $this->actingAsCmsUser();
        config(['services.postiz.url' => null]);

        $this->get(route('cms.social-media-posts.index'))
            ->assertOk()
            ->assertSee('Postiz is not configured yet.')
            ->assertDontSee(route('cms.social-media-posts.create'));
        Http::assertNothingSent();
    }

    public function test_index_lists_the_month_posts_with_their_accounts(): void
    {
        $this->actingAsCmsUser();
        $this->linkedAccount('channel-ig', ['account_name' => 'Karpet Merah Official'], 'Karpet Merah');
        $this->fakePosts();

        $this->get(route('cms.social-media-posts.index', ['month' => '2026-12']))
            ->assertOk()
            ->assertViewHas('totalPosts', 3)
            ->assertViewHas('stateCounts', ['QUEUE' => 1, 'PUBLISHED' => 1, 'ERROR' => 1, 'DRAFT' => 0])
            ->assertSeeInOrder(['20 Dec 2026 10:00', '10 Dec 2026 10:00', '05 Dec 2026 10:00'])
            ->assertSee('Karpet Merah Official')
            ->assertSee('Karpet Merah')
            ->assertSee('Promo akhir tahun')
            ->assertSee('Other Brand')
            ->assertSee('Not linked to a CMS account')
            ->assertSee('https://www.instagram.com/p/abc', false)
            ->assertSee('Media is required')
            ->assertSee(route('cms.social-media-posts.destroy', ['postId' => 'post-queue', 'month' => '2026-12']), false)
            ->assertSee(route('cms.social-media-posts.destroy', ['postId' => 'post-error', 'month' => '2026-12']), false)
            ->assertDontSee(route('cms.social-media-posts.destroy', ['postId' => 'post-published', 'month' => '2026-12']), false)
            ->assertSee(route('cms.social-media-posts.insights', ['postId' => 'post-published']), false)
            ->assertDontSee(route('cms.social-media-posts.insights', ['postId' => 'post-queue']), false)
            ->assertDontSee(route('cms.social-media-posts.insights', ['postId' => 'post-error']), false);

        Http::assertSent(fn (Request $request): bool => $request->data() === [
            'startDate' => '2026-11-30T17:00:00.000Z',
            'endDate' => '2026-12-31T16:59:59.999Z',
        ]);
    }

    public function test_index_filters_by_status_and_account(): void
    {
        $this->actingAsCmsUser();
        $account = $this->linkedAccount('channel-ig');
        $this->fakePosts();

        $this->get(route('cms.social-media-posts.index', ['month' => '2026-12', 'state' => 'ERROR']))
            ->assertOk()
            ->assertViewHas('selectedState', 'ERROR')
            ->assertViewHas('posts', fn ($posts): bool => $posts->pluck('id')->all() === ['post-error'])
            ->assertSee('Reset');

        $this->get(route('cms.social-media-posts.index', ['month' => '2026-12', 'account' => $account->id]))
            ->assertOk()
            ->assertViewHas('totalPosts', 2)
            ->assertViewHas('stateCounts', ['QUEUE' => 1, 'PUBLISHED' => 0, 'ERROR' => 1, 'DRAFT' => 0])
            ->assertDontSee('Other Brand');
    }

    public function test_an_invalid_month_falls_back_to_the_current_month(): void
    {
        $this->actingAsCmsUser();
        Http::fake([self::API_URL.'/posts*' => Http::response(['posts' => []])]);

        $this->get(route('cms.social-media-posts.index', ['month' => '2026-13', 'state' => 'UNKNOWN']))
            ->assertOk()
            ->assertViewHas('month', fn (CarbonImmutable $month): bool => $month->format('Y-m-d') === '2026-12-01')
            ->assertViewHas('selectedState', null)
            ->assertSee('No posts in December 2026.');
    }

    public function test_index_shows_postiz_errors(): void
    {
        $this->actingAsCmsUser();
        Http::fake([self::API_URL.'/posts*' => Http::response(['message' => 'Server down'], 500)]);

        $this->get(route('cms.social-media-posts.index'))
            ->assertOk()
            ->assertSee('Postiz returned an error (HTTP 500). Server down')
            ->assertDontSee('Publish Date');
    }

    public function test_insights_return_every_metric_and_the_three_headline_figures(): void
    {
        $this->actingAsCmsUser();
        Http::fake([self::API_URL.'/analytics/post/post-1*' => Http::response([
            ['label' => 'Reach', 'data' => [['total' => '900']]],
            ['label' => 'Comments', 'data' => [['total' => '4']]],
            ['label' => 'Likes', 'data' => [['total' => '1250']]],
            ['label' => 'Shares', 'data' => [['total' => '7']]],
            ['label' => 'Views', 'data' => [['total' => '3400']]],
        ])]);

        $this->getJson(route('cms.social-media-posts.insights', ['postId' => 'post-1']))
            ->assertOk()
            ->assertExactJson([
                'metrics' => [
                    ['label' => 'Reach', 'value' => '900'],
                    ['label' => 'Comments', 'value' => '4'],
                    ['label' => 'Likes', 'value' => '1.250'],
                    ['label' => 'Shares', 'value' => '7'],
                    ['label' => 'Views', 'value' => '3.400'],
                ],
                'headline' => [
                    ['label' => 'Views', 'value' => '3.400', 'icon' => 'fa-solid fa-eye'],
                    ['label' => 'Likes', 'value' => '1.250', 'icon' => 'fa-solid fa-heart'],
                    ['label' => 'Comments', 'value' => '4', 'icon' => 'fa-solid fa-comment'],
                ],
            ]);
    }

    public function test_insights_are_empty_until_the_platform_reports_them(): void
    {
        $this->actingAsCmsUser();
        Http::fake([self::API_URL.'/analytics/post/post-1*' => Http::response([])]);

        $this->getJson(route('cms.social-media-posts.insights', ['postId' => 'post-1']))
            ->assertOk()
            ->assertExactJson(['metrics' => [], 'headline' => []]);
    }

    public function test_insights_report_postiz_errors(): void
    {
        $this->actingAsCmsUser();
        Http::fake([self::API_URL.'/analytics/post/post-1*' => Http::response(['message' => 'Server down'], 500)]);

        $this->getJson(route('cms.social-media-posts.insights', ['postId' => 'post-1']))
            ->assertStatus(502)
            ->assertExactJson(['message' => 'Postiz returned an error (HTTP 500). Server down']);
    }

    public function test_create_lists_active_linked_accounts_with_their_channel_status(): void
    {
        $this->actingAsCmsUser();
        $this->linkedAccount('channel-ig', ['account_name' => 'Available Account']);
        $this->linkedAccount('channel-x', ['account_name' => 'Disabled Channel Account', 'platform' => SocialMediaAccount::PLATFORM_X]);
        $this->linkedAccount('channel-gone', ['account_name' => 'Missing Channel Account']);
        $this->linkedAccount('channel-fb', ['account_name' => 'Inactive Account', 'is_active' => false]);
        SocialMediaAccount::factory()->create(['account_name' => 'Unlinked Account']);
        $this->fakeIntegrations();

        $this->get(route('cms.social-media-posts.create'))
            ->assertOk()
            ->assertSee('Available Account')
            ->assertSee('Disabled Channel Account')
            ->assertSee('Channel disabled in Postiz')
            ->assertSee('Missing Channel Account')
            ->assertSee('Channel not found in Postiz')
            ->assertDontSee('Inactive Account')
            ->assertDontSee('Unlinked Account')
            ->assertViewHas('accountOptions', fn ($accountOptions): bool => $accountOptions->where('isAvailable', true)->count() === 1);
    }

    public function test_create_without_linked_accounts_points_to_the_account_form(): void
    {
        $this->actingAsCmsUser();
        $this->fakeIntegrations();

        $this->get(route('cms.social-media-posts.create'))
            ->assertOk()
            ->assertSee('No active account is linked to a Postiz channel yet.')
            ->assertSee(route('cms.social-media.index'), false);
    }

    public function test_create_returns_to_the_list_when_postiz_is_unavailable(): void
    {
        $this->actingAsCmsUser();
        config(['services.postiz.key' => null]);

        $this->get(route('cms.social-media-posts.create'))
            ->assertRedirect(route('cms.social-media-posts.index'))
            ->assertSessionHas('error', 'Postiz is not configured yet. Fill in POSTIZ_API_URL and POSTIZ_API_KEY in the .env file.');

        config(['services.postiz.key' => 'secret-key']);
        Http::fake([self::API_URL.'/integrations' => Http::failedConnection()]);

        $this->get(route('cms.social-media-posts.create'))
            ->assertRedirect(route('cms.social-media-posts.index'))
            ->assertSessionHas('error', 'Postiz could not be reached. Check POSTIZ_API_URL and make sure the Postiz server is running.');
    }

    public function test_a_post_with_media_is_scheduled_on_every_chosen_account(): void
    {
        $this->actingAsCmsUser();
        $instagram = $this->linkedAccount('channel-ig');
        $facebook = $this->linkedAccount('channel-fb', ['platform' => SocialMediaAccount::PLATFORM_FACEBOOK]);
        $this->fakeIntegrations();
        Http::fake([
            self::API_URL.'/upload' => Http::response(['id' => 'media-1', 'path' => 'https://postiz.test/uploads/promo.jpg', 'status' => 'ready']),
            self::API_URL.'/posts' => Http::response([['postId' => 'post-1', 'integration' => 'channel-ig'], ['postId' => 'post-2', 'integration' => 'channel-fb']]),
        ]);

        $this->post(route('cms.social-media-posts.store'), [
            'account_ids' => [$instagram->id, $facebook->id],
            'content' => 'Promo akhir tahun',
            'type' => 'schedule',
            'scheduled_at' => '2026-12-20T10:30',
            'media' => [UploadedFile::fake()->image('promo.jpg')],
        ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('cms.social-media-posts.index', ['month' => '2026-12']))
            ->assertSessionHas('status', 'The post is scheduled for 20 Dec 2026 10:30 on 2 accounts.');

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST' || $request->url() !== self::API_URL.'/posts') {
                return false;
            }

            $posts = collect($request['posts'])->keyBy('integration.id');

            return $request['type'] === 'schedule'
                && $request['date'] === '2026-12-20T03:30:00.000Z'
                && $posts->keys()->sort()->values()->all() === ['channel-fb', 'channel-ig']
                && $posts['channel-ig']['settings'] === ['__type' => 'instagram', 'post_type' => 'post']
                && $posts['channel-fb']['settings'] === ['__type' => 'facebook']
                && $posts['channel-ig']['value'] === [[
                    'content' => 'Promo akhir tahun',
                    'image' => [['id' => 'media-1', 'path' => 'https://postiz.test/uploads/promo.jpg']],
                ]];
        });
    }

    public function test_posting_now_ignores_the_schedule_field(): void
    {
        $this->actingAsCmsUser();
        $facebook = $this->linkedAccount('channel-fb', ['platform' => SocialMediaAccount::PLATFORM_FACEBOOK]);
        $this->fakeIntegrations();
        Http::fake([self::API_URL.'/posts' => Http::response([['postId' => 'post-1', 'integration' => 'channel-fb']])]);

        $this->post(route('cms.social-media-posts.store'), [
            'account_ids' => [$facebook->id],
            'content' => 'Halo semua',
            'type' => 'now',
            'scheduled_at' => '2020-01-01T00:00',
        ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'The post has been sent to 1 account for publishing.');

        Http::assertSent(fn (Request $request): bool => $request->url() === self::API_URL.'/posts'
            && $request['type'] === 'now'
            && $request['date'] === '2026-12-18T03:00:00.000Z'
            && $request['posts'][0]['value'][0]['image'] === []);
    }

    public function test_a_draft_without_a_date_is_saved_for_now(): void
    {
        $this->actingAsCmsUser();
        $facebook = $this->linkedAccount('channel-fb', ['platform' => SocialMediaAccount::PLATFORM_FACEBOOK]);
        $this->fakeIntegrations();
        Http::fake([self::API_URL.'/posts' => Http::response([['postId' => 'post-1', 'integration' => 'channel-fb']])]);

        $this->post(route('cms.social-media-posts.store'), [
            'account_ids' => [$facebook->id],
            'content' => 'Draft caption',
            'type' => 'draft',
            'scheduled_at' => '',
        ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'The post is saved as a draft for 1 account.');

        Http::assertSent(fn (Request $request): bool => $request->url() === self::API_URL.'/posts'
            && $request['type'] === 'draft'
            && $request['date'] === '2026-12-18T03:00:00.000Z');
    }

    public function test_instagram_posts_need_media(): void
    {
        $this->actingAsCmsUser();
        $instagram = $this->linkedAccount('channel-ig');
        $this->fakeIntegrations();

        $this->from(route('cms.social-media-posts.create'))
            ->post(route('cms.social-media-posts.store'), $this->postPayload([$instagram->id]))
            ->assertRedirect(route('cms.social-media-posts.create'))
            ->assertSessionHasErrors(['media' => 'Instagram, TikTok and YouTube posts need at least one image or video.']);

        $this->assertNoPostWasCreated();
    }

    public function test_youtube_posts_need_a_video(): void
    {
        $this->actingAsCmsUser();
        $youtube = $this->linkedAccount('channel-yt', ['platform' => SocialMediaAccount::PLATFORM_YOUTUBE]);
        $this->fakeIntegrations();

        $this->post(route('cms.social-media-posts.store'), $this->postPayload([$youtube->id], [
            'media' => [UploadedFile::fake()->image('cover.jpg')],
        ]))->assertSessionHasErrors(['media' => 'YouTube posts need an MP4 video.']);

        $this->assertNoPostWasCreated();
    }

    public function test_accounts_whose_postiz_channel_is_disabled_are_rejected(): void
    {
        $this->actingAsCmsUser();
        $account = $this->linkedAccount('channel-x', ['account_name' => 'Old X', 'platform' => SocialMediaAccount::PLATFORM_X]);
        $this->fakeIntegrations();

        $this->post(route('cms.social-media-posts.store'), $this->postPayload([$account->id]))
            ->assertSessionHasErrors(['account_ids' => 'These accounts have no active channel in Postiz: Old X.']);

        $this->assertNoPostWasCreated();
    }

    public function test_only_active_linked_accounts_can_be_chosen(): void
    {
        $this->actingAsCmsUser();
        $unlinked = SocialMediaAccount::factory()->create();
        $inactive = $this->linkedAccount('channel-fb', ['is_active' => false]);

        $this->post(route('cms.social-media-posts.store'), $this->postPayload([$unlinked->id, $inactive->id]))
            ->assertSessionHasErrors([
                'account_ids.0' => 'Only active accounts linked to a Postiz channel can be posted to.',
                'account_ids.1' => 'Only active accounts linked to a Postiz channel can be posted to.',
            ]);

        $this->post(route('cms.social-media-posts.store'), $this->postPayload([]))
            ->assertSessionHasErrors(['account_ids' => 'Choose at least one account.']);

        Http::assertNothingSent();
    }

    public function test_a_schedule_must_be_in_the_future(): void
    {
        $this->actingAsCmsUser();
        $facebook = $this->linkedAccount('channel-fb', ['platform' => SocialMediaAccount::PLATFORM_FACEBOOK]);

        $this->post(route('cms.social-media-posts.store'), $this->postPayload([$facebook->id], ['scheduled_at' => '2026-12-18T09:00']))
            ->assertSessionHasErrors(['scheduled_at' => 'The schedule must be in the future.']);

        $this->post(route('cms.social-media-posts.store'), $this->postPayload([$facebook->id], ['scheduled_at' => '']))
            ->assertSessionHasErrors(['scheduled_at' => 'Choose when the post should be published.']);

        Http::assertNothingSent();
    }

    public function test_unsupported_media_is_rejected(): void
    {
        $this->actingAsCmsUser();
        $facebook = $this->linkedAccount('channel-fb', ['platform' => SocialMediaAccount::PLATFORM_FACEBOOK]);

        $this->post(route('cms.social-media-posts.store'), $this->postPayload([$facebook->id], [
            'media' => [UploadedFile::fake()->create('brief.pdf', 10, 'application/pdf')],
        ]))->assertSessionHasErrors(['media.0' => 'Media must be a JPG, PNG, GIF or WEBP image, or an MP4 video.']);

        Http::assertNothingSent();
    }

    public function test_postiz_failures_return_to_the_form_with_the_message(): void
    {
        $this->actingAsCmsUser();
        $instagram = $this->linkedAccount('channel-ig');
        $this->fakeIntegrations();
        Http::fake([self::API_URL.'/upload' => Http::response(['message' => 'Too large'], 413)]);

        $this->from(route('cms.social-media-posts.create'))
            ->post(route('cms.social-media-posts.store'), $this->postPayload([$instagram->id], [
                'media' => [UploadedFile::fake()->image('promo.jpg')],
            ]))
            ->assertRedirect(route('cms.social-media-posts.create'))
            ->assertSessionHas('error', 'The upload is too large for Postiz. Too large')
            ->assertSessionHasInput('content', 'Promo akhir tahun');

        $this->assertNoPostWasCreated();
    }

    public function test_a_post_can_be_deleted(): void
    {
        $this->actingAsCmsUser();
        Http::fake([self::API_URL.'/posts/post-1' => Http::response(['id' => 'post-1'])]);

        $this->delete(route('cms.social-media-posts.destroy', ['postId' => 'post-1', 'month' => '2026-11']))
            ->assertRedirect(route('cms.social-media-posts.index', ['month' => '2026-11']))
            ->assertSessionHas('status', 'The post has been deleted from Postiz.');

        $this->deleteJson(route('cms.social-media-posts.destroy', ['postId' => 'post-1']))
            ->assertOk()
            ->assertJson(['success' => true, 'message' => 'The post has been deleted from Postiz.']);

        Http::assertSentCount(2);
    }

    public function test_a_failed_delete_shows_the_postiz_message(): void
    {
        $this->actingAsCmsUser();
        Http::fake([self::API_URL.'/posts/post-1' => Http::response([], 404)]);

        $this->delete(route('cms.social-media-posts.destroy', ['postId' => 'post-1']))
            ->assertRedirect(route('cms.social-media-posts.index'))
            ->assertSessionHas('error', 'Postiz could not find the requested data.');
    }

    private function actingAsCmsUser(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-cms'])->create());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function linkedAccount(string $channelId, array $attributes = [], ?string $companyName = null): SocialMediaAccount
    {
        $company = Company::factory()->create($companyName === null ? [] : ['name' => $companyName]);

        return SocialMediaAccount::factory()->for($company)->create([
            'postiz_integration_id' => $channelId,
            ...$attributes,
        ]);
    }

    private function fakeIntegrations(): void
    {
        Http::fake([self::API_URL.'/integrations' => Http::response([
            ['id' => 'channel-ig', 'name' => 'Karpet IG', 'identifier' => 'instagram', 'disabled' => false],
            ['id' => 'channel-fb', 'name' => 'Karpet FB', 'identifier' => 'facebook', 'disabled' => false],
            ['id' => 'channel-yt', 'name' => 'Karpet YT', 'identifier' => 'youtube', 'disabled' => false],
            ['id' => 'channel-x', 'name' => 'Old X', 'identifier' => 'x', 'disabled' => true],
        ])]);
    }

    private function fakePosts(): void
    {
        Http::fake([self::API_URL.'/posts*' => Http::response(['posts' => [
            [
                'id' => 'post-published',
                'content' => 'Published caption',
                'publishDate' => '2026-12-05T03:00:00.000Z',
                'state' => 'PUBLISHED',
                'releaseURL' => 'https://www.instagram.com/p/abc',
                'integration' => ['id' => 'channel-other', 'providerIdentifier' => 'instagram', 'name' => 'Other Brand'],
            ],
            [
                'id' => 'post-queue',
                'content' => '<p>Promo <strong>akhir</strong> tahun</p>',
                'publishDate' => '2026-12-20T03:00:00.000Z',
                'state' => 'QUEUE',
                'integration' => ['id' => 'channel-ig', 'providerIdentifier' => 'instagram', 'name' => 'Karpet IG'],
            ],
            [
                'id' => 'post-error',
                'content' => 'Broken post',
                'publishDate' => '2026-12-10T03:00:00.000Z',
                'state' => 'ERROR',
                'error' => 'Media is required',
                'integration' => ['id' => 'channel-ig', 'providerIdentifier' => 'instagram', 'name' => 'Karpet IG'],
            ],
        ]])]);
    }

    /**
     * @param  list<string>  $accountIds
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function postPayload(array $accountIds, array $overrides = []): array
    {
        return [
            'account_ids' => $accountIds,
            'content' => 'Promo akhir tahun',
            'type' => 'schedule',
            'scheduled_at' => '2026-12-20T10:30',
            ...$overrides,
        ];
    }

    private function assertNoPostWasCreated(): void
    {
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && $request->url() === self::API_URL.'/posts');
    }
}
