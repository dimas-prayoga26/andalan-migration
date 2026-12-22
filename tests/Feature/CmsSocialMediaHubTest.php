<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\SocialMediaAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CmsSocialMediaHubTest extends TestCase
{
    use RefreshDatabase;

    private const POSTIZ_API_URL = 'https://postiz.test/api/public/v1';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('cms.social-media-hub.index'))->assertRedirect(route('login'));
    }

    public function test_hub_is_forbidden_without_the_cms_permission(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-settings'])->create());

        $this->get(route('cms.social-media-hub.index'))->assertForbidden();
    }

    public function test_the_tabs_run_hub_accounts_posts_with_an_arrow_between_each(): void
    {
        $this->actingAsCmsUser();
        $arrow = '<li class="social-media-tabs-arrow" aria-hidden="true">';

        $response = $this->get(route('cms.social-media.index'))
            ->assertOk()
            ->assertSeeInOrder([
                '<a class="nav-link" href="'.route('cms.social-media-hub.index').'">',
                $arrow,
                '<a class="nav-link active" href="'.route('cms.social-media.index').'" aria-current="page">',
                $arrow,
                '<a class="nav-link" href="'.route('cms.social-media-posts.index').'">',
            ], false);

        $this->assertSame(2, substr_count($response->getContent(), $arrow));
    }

    public function test_social_media_is_one_sidebar_menu_with_a_tab_per_section(): void
    {
        $this->actingAsCmsUser();
        $tabs = [
            'Hub' => route('cms.social-media-hub.index'),
            'Accounts' => route('cms.social-media.index'),
            'Posts' => route('cms.social-media-posts.index'),
        ];

        foreach ($tabs as $currentTab => $currentUrl) {
            $response = $this->get($currentUrl)
                ->assertOk()
                ->assertSee('<a class="active" href="'.route('cms.social-media-hub.index').'">Social Media</a>', false)
                ->assertDontSee('>Social Media Hub</a>', false)
                ->assertDontSee('>Social Media Posts</a>', false);

            foreach ($tabs as $tab => $url) {
                $response->assertSee($tab === $currentTab
                    ? '<a class="nav-link active" href="'.$url.'" aria-current="page">'
                    : '<a class="nav-link" href="'.$url.'">', false);
            }
        }
    }

    public function test_the_sidebar_menu_is_not_highlighted_outside_social_media(): void
    {
        $this->actingAsCmsUser();

        $sidebar = (string) view('layouts.sidebar')->render();

        $this->assertStringContainsString('<a class="" href="'.route('cms.social-media-hub.index').'">Social Media</a>', $sidebar);
    }

    public function test_hub_shows_an_empty_state_without_accounts(): void
    {
        $this->actingAsCmsUser();

        $this->get(route('cms.social-media-hub.index'))
            ->assertOk()
            ->assertViewHas('summary', ['total' => 0, 'active' => 0, 'inactive' => 0, 'companies' => 0])
            ->assertSee('No social media accounts yet.')
            ->assertSee('Connect the first Facebook Page or Instagram account through Meta to see it here.')
            ->assertDontSee('Account Directory');
    }

    public function test_hub_summarises_accounts_per_platform_and_company(): void
    {
        $this->actingAsCmsUser();
        $this->createAccounts();

        $this->get(route('cms.social-media-hub.index'))
            ->assertOk()
            ->assertViewHas('summary', ['total' => 4, 'active' => 3, 'inactive' => 1, 'companies' => 2])
            ->assertViewHas('usedPlatforms', ['instagram', 'tiktok', 'youtube'])
            ->assertViewHas('platformBreakdown', fn (array $platformRows): bool => array_map(
                fn (array $platformRow): array => [$platformRow['key'], $platformRow['total'], $platformRow['active'], $platformRow['share']],
                $platformRows,
            ) === [
                ['instagram', 2, 2, 50],
                ['tiktok', 1, 0, 25],
                ['youtube', 1, 1, 25],
            ])
            ->assertViewHas('companyBreakdown', [
                ['name' => 'Alpha Group', 'total' => 2, 'active' => 1, 'platforms' => ['instagram' => 1, 'tiktok' => 1]],
                ['name' => 'Beta Corp', 'total' => 2, 'active' => 2, 'platforms' => ['instagram' => 1, 'youtube' => 1]],
            ]);
    }

    public function test_directory_lists_accounts_by_company_then_platform_order(): void
    {
        $this->actingAsCmsUser();
        $this->createAccounts();

        $this->get(route('cms.social-media-hub.index'))
            ->assertOk()
            ->assertSeeInOrder(['Zed Instagram', 'Alpha TikTok', 'Beta Instagram', 'Beta YouTube'])
            ->assertSee('@zed.instagram')
            ->assertSee('Inactive');
    }

    public function test_directory_escapes_account_names(): void
    {
        $this->actingAsCmsUser();
        SocialMediaAccount::factory()->create(['account_name' => '<script>alert(1)</script>']);

        $this->get(route('cms.social-media-hub.index'))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_hub_can_be_filtered_by_company_and_platform(): void
    {
        $this->actingAsCmsUser();
        ['alpha' => $alpha] = $this->createAccounts();

        $this->get(route('cms.social-media-hub.index', ['company' => $alpha->id]))
            ->assertOk()
            ->assertViewHas('selectedCompanyId', $alpha->id)
            ->assertViewHas('summary', fn (array $summary): bool => $summary['total'] === 2 && $summary['companies'] === 1)
            ->assertSee('Zed Instagram')
            ->assertDontSee('Beta YouTube');

        $this->get(route('cms.social-media-hub.index', ['platform' => SocialMediaAccount::PLATFORM_INSTAGRAM]))
            ->assertOk()
            ->assertViewHas('selectedPlatform', SocialMediaAccount::PLATFORM_INSTAGRAM)
            ->assertViewHas('usedPlatforms', ['instagram'])
            ->assertSee('Beta Instagram')
            ->assertDontSee('Alpha TikTok');

        $this->get(route('cms.social-media-hub.index', ['company' => $alpha->id, 'platform' => SocialMediaAccount::PLATFORM_TIKTOK]))
            ->assertOk()
            ->assertViewHas('summary', fn (array $summary): bool => $summary['total'] === 1)
            ->assertSee('Alpha TikTok')
            ->assertDontSee('Zed Instagram')
            ->assertSee('Reset');
    }

    public function test_filters_with_no_match_show_their_own_empty_state(): void
    {
        $this->actingAsCmsUser();
        ['alpha' => $alpha] = $this->createAccounts();

        $this->get(route('cms.social-media-hub.index', ['company' => $alpha->id, 'platform' => SocialMediaAccount::PLATFORM_YOUTUBE]))
            ->assertOk()
            ->assertViewHas('summary', fn (array $summary): bool => $summary['total'] === 0)
            ->assertSee('No accounts match these filters.')
            ->assertDontSee('No social media accounts yet.');
    }

    public function test_unknown_filters_are_ignored(): void
    {
        $this->actingAsCmsUser();
        $this->createAccounts();
        $companyWithoutAccounts = Company::factory()->create(['name' => 'Gamma Without Accounts']);

        $this->get(route('cms.social-media-hub.index', ['company' => $companyWithoutAccounts->id, 'platform' => 'myspace']))
            ->assertOk()
            ->assertViewHas('selectedCompanyId', null)
            ->assertViewHas('selectedPlatform', null)
            ->assertViewHas('summary', fn (array $summary): bool => $summary['total'] === 4)
            ->assertViewHas('companies', fn (Collection $companies): bool => $companies->pluck('name')->all() === ['Alpha Group', 'Beta Corp'])
            ->assertDontSee('Reset');
    }

    public function test_hub_explains_when_postiz_is_not_configured(): void
    {
        $this->actingAsCmsUser();
        $account = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-ig']);

        $this->get(route('cms.social-media-hub.index'))
            ->assertOk()
            ->assertViewHas('postiz', fn (array $postiz): bool => $postiz['configured'] === false && $postiz['linkedCount'] === 1)
            ->assertSee('Postiz is not configured yet.', false)
            ->assertSee('<i class="fa-solid fa-link me-1" aria-hidden="true"></i>Connected', false)
            ->assertDontSee(route('cms.social-media-hub.analytics', $account), false);
    }

    public function test_hub_shows_the_postiz_status_and_this_months_posts(): void
    {
        $this->actingAsCmsUser();
        $this->configurePostiz();
        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', 'Asia/Jakarta'));
        ['alpha' => $alpha] = $this->createAccounts();
        $linkedAccount = SocialMediaAccount::factory()->for($alpha)->create(['account_name' => 'Linked IG', 'postiz_integration_id' => 'channel-ig']);
        $this->fakePostiz();

        $this->get(route('cms.social-media-hub.index'))
            ->assertOk()
            ->assertViewHas('postiz', [
                'configured' => true,
                'error' => null,
                'channelCount' => 2,
                'linkedCount' => 1,
                'totalPosts' => 3,
                'stateCounts' => ['QUEUE' => 2, 'PUBLISHED' => 1, 'ERROR' => 0, 'DRAFT' => 0],
            ])
            ->assertSee('Connected')
            ->assertSee('1 of 5 accounts linked')
            ->assertSee(route('cms.social-media-posts.create'), false)
            ->assertSee(route('cms.social-media-hub.analytics', $linkedAccount), false);

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::POSTIZ_API_URL.'/posts')
            && $request->data() === ['startDate' => '2026-11-30T17:00:00.000Z', 'endDate' => '2026-12-31T16:59:59.999Z']);
    }

    public function test_a_filtered_hub_counts_only_posts_of_the_listed_accounts(): void
    {
        $this->actingAsCmsUser();
        $this->configurePostiz();
        ['alpha' => $alpha] = $this->createAccounts();
        SocialMediaAccount::factory()->for($alpha)->create(['postiz_integration_id' => 'channel-ig']);
        $this->fakePostiz();

        $this->get(route('cms.social-media-hub.index', ['company' => $alpha->id]))
            ->assertOk()
            ->assertViewHas('postiz', fn (array $postiz): bool => $postiz['totalPosts'] === 2
                && $postiz['stateCounts'] === ['QUEUE' => 1, 'PUBLISHED' => 1, 'ERROR' => 0, 'DRAFT' => 0]);
    }

    public function test_hub_shows_postiz_errors(): void
    {
        $this->actingAsCmsUser();
        $this->configurePostiz();
        Http::fake([self::POSTIZ_API_URL.'/integrations' => Http::response(['message' => 'Unauthorized'], 401)]);

        $this->get(route('cms.social-media-hub.index'))
            ->assertOk()
            ->assertSee('Postiz rejected the API key. Check POSTIZ_API_KEY. Unauthorized')
            ->assertDontSee(route('cms.social-media-posts.create'), false);
    }

    public function test_analytics_page_shows_the_postiz_metrics_of_a_linked_account(): void
    {
        $this->actingAsCmsUser();
        $this->configurePostiz();
        $account = SocialMediaAccount::factory()->create(['account_name' => 'Linked IG', 'username' => 'linked.ig', 'postiz_integration_id' => 'channel-ig']);
        Http::fake([self::POSTIZ_API_URL.'/analytics/channel-ig*' => Http::response([
            ['label' => 'Followers', 'data' => [['total' => 1200], ['total' => 300]], 'percentageChange' => 4.5],
            ['label' => 'Reach', 'data' => [['total' => 50]], 'percentageChange' => -2],
        ])]);

        $this->get(route('cms.social-media-hub.analytics', ['socialMediaAccount' => $account, 'days' => 7]))
            ->assertOk()
            ->assertViewHas('days', 7)
            ->assertSee('Linked IG')
            ->assertSee('@linked.ig')
            ->assertSeeInOrder(['Followers', '1.500', 'Reach', '50'])
            ->assertDontSee('4,5%');

        Http::assertSent(fn (Request $request): bool => $request->data() === ['date' => 7]);
    }

    public function test_analytics_period_falls_back_to_thirty_days(): void
    {
        $this->actingAsCmsUser();
        $this->configurePostiz();
        $account = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-ig']);
        Http::fake([self::POSTIZ_API_URL.'/analytics/channel-ig*' => Http::response([])]);

        $this->get(route('cms.social-media-hub.analytics', ['socialMediaAccount' => $account, 'days' => 365]))
            ->assertOk()
            ->assertViewHas('days', 30)
            ->assertSee('Postiz has no statistics for this account in the last 30 days.');
    }

    public function test_analytics_page_shows_postiz_errors(): void
    {
        $this->actingAsCmsUser();
        $this->configurePostiz();
        $account = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-ig']);
        Http::fake([self::POSTIZ_API_URL.'/analytics/channel-ig*' => Http::failedConnection()]);

        $this->get(route('cms.social-media-hub.analytics', $account))
            ->assertOk()
            ->assertSee('Postiz could not be reached.');
    }

    public function test_analytics_needs_a_linked_account_and_the_cms_permission(): void
    {
        $unlinkedAccount = SocialMediaAccount::factory()->create();

        $this->actingAs(User::factory()->activeEmployee(['view-settings'])->create());
        $this->get(route('cms.social-media-hub.analytics', $unlinkedAccount))->assertForbidden();

        $this->actingAsCmsUser();
        $this->get(route('cms.social-media-hub.analytics', $unlinkedAccount))
            ->assertRedirect(route('cms.social-media-hub.index'))
            ->assertSessionHas('error', 'This account is not linked to a Postiz channel yet.');

        Http::assertNothingSent();
    }

    private function actingAsCmsUser(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-cms'])->create());
    }

    private function configurePostiz(): void
    {
        config([
            'services.postiz.url' => self::POSTIZ_API_URL,
            'services.postiz.key' => 'secret-key',
        ]);
    }

    private function fakePostiz(): void
    {
        Http::fake([
            self::POSTIZ_API_URL.'/integrations' => Http::response([
                ['id' => 'channel-ig', 'name' => 'Linked IG', 'identifier' => 'instagram'],
                ['id' => 'channel-other', 'name' => 'Other', 'identifier' => 'facebook'],
            ]),
            self::POSTIZ_API_URL.'/posts*' => Http::response(['posts' => [
                ['id' => 'post-1', 'state' => 'QUEUE', 'integration' => ['id' => 'channel-ig']],
                ['id' => 'post-2', 'state' => 'PUBLISHED', 'integration' => ['id' => 'channel-ig']],
                ['id' => 'post-3', 'state' => 'QUEUE', 'integration' => ['id' => 'channel-other']],
            ]]),
        ]);
    }

    /**
     * Two companies with four accounts, created out of display order so sorting is exercised.
     *
     * @return array{alpha: Company, beta: Company}
     */
    private function createAccounts(): array
    {
        $beta = Company::factory()->create(['name' => 'Beta Corp']);
        $alpha = Company::factory()->create(['name' => 'Alpha Group']);

        SocialMediaAccount::factory()->for($beta)->create([
            'account_name' => 'Beta YouTube',
            'platform' => SocialMediaAccount::PLATFORM_YOUTUBE,
        ]);
        SocialMediaAccount::factory()->for($beta)->create(['account_name' => 'Beta Instagram']);
        SocialMediaAccount::factory()->for($alpha)->create([
            'account_name' => 'Alpha TikTok',
            'platform' => SocialMediaAccount::PLATFORM_TIKTOK,
            'is_active' => false,
        ]);
        SocialMediaAccount::factory()->for($alpha)->create([
            'account_name' => 'Zed Instagram',
            'username' => 'zed.instagram',
        ]);

        return ['alpha' => $alpha, 'beta' => $beta];
    }
}
