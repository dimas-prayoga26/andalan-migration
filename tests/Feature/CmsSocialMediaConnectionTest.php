<?php

namespace Tests\Feature;

use App\Http\Controllers\Cms\SocialMediaConnectionController;
use App\Models\Company;
use App\Models\SocialMediaAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CmsSocialMediaConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const POSTIZ_API_URL = 'https://postiz.test/api/public/v1';

    private const CONNECT_LINK = 'https://postiz.test/integrations/connect/token-123';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.postiz.url' => self::POSTIZ_API_URL, 'services.postiz.key' => 'secret-key']);
    }

    public function test_guests_and_users_without_the_cms_permission_cannot_connect_accounts(): void
    {
        $company = Company::factory()->create();

        $this->post(route('cms.social-media-hub.connections.store'))->assertRedirect(route('login'));
        $this->get(route('cms.social-media-hub.connections.callback'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->activeEmployee(['view-settings'])->create());

        $this->post(route('cms.social-media-hub.connections.store'), ['company_id' => $company->id, 'platform' => 'facebook'])->assertForbidden();
        $this->post(route('cms.social-media.connect', SocialMediaAccount::factory()->create()))->assertForbidden();
        $this->get(route('cms.social-media-hub.connections.callback', ['added' => 'facebook']))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_a_kept_account_is_sent_to_meta_to_connect_again(): void
    {
        $this->actingAsCmsUser();
        $this->fakePostiz([['id' => 'channel-other', 'name' => 'Other Page', 'identifier' => 'facebook']]);
        $account = SocialMediaAccount::factory()->create(['platform' => SocialMediaAccount::PLATFORM_FACEBOOK]);

        $this->post(route('cms.social-media.connect', $account))
            ->assertRedirect(self::CONNECT_LINK)
            ->assertSessionHas(SocialMediaConnectionController::SESSION_KEY, fn (array $connection): bool => $connection['account_id'] === $account->id
                && $connection['company_id'] === $account->company_id
                && $connection['platform'] === 'facebook'
                && $connection['existing_channel_ids'] === ['channel-other']);

        Http::assertSent(fn (Request $request): bool => $request->url() === self::POSTIZ_API_URL.'/integrations/connect' && $request['integration'] === 'facebook');
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function accountsThatCannotReconnect(): array
    {
        return [
            'already connected' => [['account_name' => 'Karpet IG', 'postiz_integration_id' => 'channel-ig'], 'Karpet IG is already connected.'],
            'platform outside Meta' => [['platform' => SocialMediaAccount::PLATFORM_TIKTOK], 'Only Facebook Pages and Instagram accounts can be connected through Meta.'],
        ];
    }

    /**
     * @param  array<string, string>  $attributes
     */
    #[DataProvider('accountsThatCannotReconnect')]
    public function test_an_account_that_cannot_connect_again_is_refused(array $attributes, string $expectedError): void
    {
        $this->actingAsCmsUser();
        $account = SocialMediaAccount::factory()->create($attributes);

        $this->post(route('cms.social-media.connect', $account))
            ->assertRedirect(route('cms.social-media.index'))
            ->assertSessionHas('error', $expectedError)
            ->assertSessionMissing(SocialMediaConnectionController::SESSION_KEY);
        Http::assertNothingSent();
    }

    public function test_a_postiz_error_while_reconnecting_returns_to_the_accounts_tab(): void
    {
        $this->actingAsCmsUser();
        Http::fake([self::POSTIZ_API_URL.'/integrations' => Http::response(['message' => 'Unauthorized'], 401)]);
        $account = SocialMediaAccount::factory()->create();

        $this->post(route('cms.social-media.connect', $account))
            ->assertRedirect(route('cms.social-media.index'))
            ->assertSessionHas('error')
            ->assertSessionMissing(SocialMediaConnectionController::SESSION_KEY);
    }

    public function test_connecting_again_links_the_new_channel_to_the_kept_account(): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create();
        $account = SocialMediaAccount::factory()->for($company)->create([
            'platform' => SocialMediaAccount::PLATFORM_INSTAGRAM,
            'account_name' => 'Karpet Merah',
            'username' => null,
            'url' => null,
            'is_active' => false,
        ]);
        $this->fakePostiz([['id' => 'channel-new', 'name' => 'Renamed on Instagram', 'identifier' => 'instagram', 'profile' => 'karpetmerah.id']]);

        $this->withSession($this->waitingConnection($company, 'instagram', [], $account->id))
            ->get(route('cms.social-media-hub.connections.callback', ['added' => 'instagram', 'msg' => 'Channel Updated']))
            ->assertRedirect(route('cms.social-media.index'))
            ->assertSessionHas('status', 'Karpet Merah is connected again.');

        $account->refresh();
        $this->assertDatabaseCount('social_media_accounts', 1);
        $this->assertSame('channel-new', $account->postiz_integration_id);
        $this->assertSame('Karpet Merah', $account->account_name);
        $this->assertSame('karpetmerah.id', $account->username);
        $this->assertSame('https://www.instagram.com/karpetmerah.id', $account->url);
        $this->assertFalse($account->is_active);
    }

    public function test_connecting_again_keeps_the_details_the_account_already_has(): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create();
        $account = SocialMediaAccount::factory()->for($company)->create([
            'platform' => SocialMediaAccount::PLATFORM_INSTAGRAM,
            'username' => 'old.name',
            'url' => 'https://www.instagram.com/old.name',
        ]);
        $this->fakePostiz([['id' => 'channel-new', 'name' => 'New', 'identifier' => 'instagram', 'profile' => 'new.name']]);

        $this->withSession($this->waitingConnection($company, 'instagram', [], $account->id))
            ->get(route('cms.social-media-hub.connections.callback', ['added' => 'instagram']));

        $account->refresh();
        $this->assertSame('channel-new', $account->postiz_integration_id);
        $this->assertSame('old.name', $account->username);
        $this->assertSame('https://www.instagram.com/old.name', $account->url);
    }

    public function test_an_unfinished_reconnect_returns_to_the_accounts_tab_and_changes_nothing(): void
    {
        $this->actingAsCmsUser();
        $account = SocialMediaAccount::factory()->create(['platform' => SocialMediaAccount::PLATFORM_FACEBOOK]);

        $this->withSession($this->waitingConnection($account->company, 'facebook', [], $account->id))
            ->get(route('cms.social-media-hub.connections.callback'))
            ->assertRedirect(route('cms.social-media.index'))
            ->assertSessionHas('error', 'The connection was cancelled. Nothing was changed.');

        $this->assertNull($account->refresh()->postiz_integration_id);
        Http::assertNothingSent();
    }

    public function test_the_hub_offers_to_connect_kept_meta_accounts_again(): void
    {
        $this->actingAsCmsUser();
        $this->fakePostiz([['id' => 'channel-ig', 'name' => 'Linked IG', 'identifier' => 'instagram']]);
        $keptPage = SocialMediaAccount::factory()->create(['platform' => SocialMediaAccount::PLATFORM_FACEBOOK]);
        $linkedAccount = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-ig']);
        $tiktok = SocialMediaAccount::factory()->create(['platform' => SocialMediaAccount::PLATFORM_TIKTOK]);

        $this->get(route('cms.social-media-hub.index'))
            ->assertOk()
            ->assertSee(route('cms.social-media.connect', $keptPage), false)
            ->assertDontSee(route('cms.social-media.connect', $linkedAccount), false)
            ->assertDontSee(route('cms.social-media.connect', $tiktok), false);
    }

    public function test_adding_an_account_sends_the_browser_to_meta_through_postiz(): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create();
        $this->fakePostiz([['id' => 'channel-old', 'name' => 'Old Page', 'identifier' => 'facebook']]);

        $this->post(route('cms.social-media-hub.connections.store'), ['company_id' => $company->id, 'platform' => 'instagram'])
            ->assertRedirect(self::CONNECT_LINK)
            ->assertSessionHas(SocialMediaConnectionController::SESSION_KEY, fn (array $connection): bool => $connection['company_id'] === $company->id
                && $connection['platform'] === 'instagram'
                && $connection['existing_channel_ids'] === ['channel-old']);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::POSTIZ_API_URL.'/integrations/connect'
            && $request->hasHeader('Authorization', 'secret-key')
            && $request['integration'] === 'instagram'
            && $request['redirectUrl'] === route('cms.social-media-hub.connections.callback')
            && $request['allowMultiple'] === false);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidConnections(): array
    {
        return [
            'no company' => [['platform' => 'facebook'], 'company_id'],
            'inactive company' => [['company_id' => 'inactive', 'platform' => 'facebook'], 'company_id'],
            'platform outside Meta' => [['company_id' => 'active', 'platform' => 'tiktok'], 'platform'],
        ];
    }

    /**
     * @param  array<string, string>  $input
     */
    #[DataProvider('invalidConnections')]
    public function test_an_incomplete_choice_is_rejected_before_meta_is_opened(array $input, string $invalidField): void
    {
        $this->actingAsCmsUser();
        $companies = [
            'active' => Company::factory()->create()->id,
            'inactive' => Company::factory()->create(['is_active' => false])->id,
        ];
        $input['company_id'] = $companies[$input['company_id'] ?? ''] ?? null;

        $this->from(route('cms.social-media-hub.index'))
            ->post(route('cms.social-media-hub.connections.store'), array_filter($input))
            ->assertRedirect(route('cms.social-media-hub.index'))
            ->assertSessionHasErrors($invalidField)
            ->assertSessionMissing(SocialMediaConnectionController::SESSION_KEY);
        Http::assertNothingSent();
    }

    public function test_a_postiz_error_is_shown_instead_of_opening_meta(): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create();
        Http::fake([self::POSTIZ_API_URL.'/integrations' => Http::response(['message' => 'Unauthorized'], 401)]);

        $this->post(route('cms.social-media-hub.connections.store'), ['company_id' => $company->id, 'platform' => 'facebook'])
            ->assertRedirect(route('cms.social-media-hub.index'))
            ->assertSessionHas('error')
            ->assertSessionMissing(SocialMediaConnectionController::SESSION_KEY);
    }

    public function test_the_new_channel_becomes_an_account_of_the_chosen_company(): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create(['name' => 'Karpet Merah']);
        $linked = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-linked']);
        $this->fakePostiz([
            ['id' => 'channel-old', 'name' => 'Old IG', 'identifier' => 'instagram', 'profile' => 'old'],
            ['id' => 'channel-linked', 'name' => 'Linked IG', 'identifier' => 'instagram', 'profile' => 'linked'],
            ['id' => 'channel-page', 'name' => 'Other Page', 'identifier' => 'facebook'],
            ['id' => 'channel-new', 'name' => 'Karpet Merah IG', 'identifier' => 'instagram', 'profile' => 'karpetmerah.id'],
        ]);

        $this->withSession($this->waitingConnection($company, 'instagram', ['channel-old']))
            ->get(route('cms.social-media-hub.connections.callback', ['added' => 'instagram', 'msg' => 'Channel Added']))
            ->assertRedirect(route('cms.social-media-hub.index'))
            ->assertSessionHas('status', 'Karpet Merah IG has been added for Karpet Merah.')
            ->assertSessionMissing(SocialMediaConnectionController::SESSION_KEY);

        $this->assertDatabaseCount('social_media_accounts', 2);
        $this->assertDatabaseHas('social_media_accounts', [
            'company_id' => $company->id,
            'platform' => SocialMediaAccount::PLATFORM_INSTAGRAM,
            'account_name' => 'Karpet Merah IG',
            'username' => 'karpetmerah.id',
            'url' => 'https://www.instagram.com/karpetmerah.id',
            'postiz_integration_id' => 'channel-new',
            'is_active' => true,
        ]);
        $this->assertModelExists($linked);
    }

    public function test_a_facebook_page_without_a_username_is_added_without_a_profile_link(): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create();
        $this->fakePostiz([['id' => 'channel-page', 'name' => 'Karpet Page', 'identifier' => 'facebook', 'profile' => null]]);

        $this->withSession($this->waitingConnection($company, 'facebook'))
            ->get(route('cms.social-media-hub.connections.callback', ['added' => 'facebook']))
            ->assertSessionHas('status', 'Karpet Page has been added for '.$company->name.'.');

        $this->assertDatabaseHas('social_media_accounts', [
            'platform' => SocialMediaAccount::PLATFORM_FACEBOOK,
            'account_name' => 'Karpet Page',
            'username' => null,
            'url' => null,
            'postiz_integration_id' => 'channel-page',
        ]);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function unfinishedConnections(): array
    {
        return [
            'cancelled' => [[], 'The connection was cancelled. Nothing was changed.'],
            'refused by Meta' => [['msg' => 'Missing permissions'], 'Meta did not connect the account: Missing permissions'],
        ];
    }

    /**
     * @param  array<string, string>  $query
     */
    #[DataProvider('unfinishedConnections')]
    public function test_an_unfinished_connection_adds_nothing(array $query, string $expectedError): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create();

        $this->withSession($this->waitingConnection($company, 'facebook'))
            ->get(route('cms.social-media-hub.connections.callback', $query))
            ->assertRedirect(route('cms.social-media-hub.index'))
            ->assertSessionHas('error', $expectedError);

        $this->assertDatabaseCount('social_media_accounts', 0);
        Http::assertNothingSent();
    }

    public function test_reconnecting_an_account_that_already_exists_adds_nothing(): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create();
        $this->fakePostiz([['id' => 'channel-old', 'name' => 'Old Page', 'identifier' => 'facebook']]);

        $this->withSession($this->waitingConnection($company, 'facebook', ['channel-old']))
            ->get(route('cms.social-media-hub.connections.callback', ['added' => 'facebook', 'msg' => 'Channel Updated']))
            ->assertSessionHas('error', 'This account was already connected, so nothing new was added. Check the Accounts tab.');

        $this->assertDatabaseCount('social_media_accounts', 0);
    }

    public function test_a_return_without_a_started_or_recent_connection_adds_nothing(): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create();
        $expectedError = 'This connection was not started here or has expired. Click Add Social Media to try again.';

        $this->get(route('cms.social-media-hub.connections.callback', ['added' => 'facebook']))
            ->assertSessionHas('error', $expectedError);

        $expired = $this->waitingConnection($company, 'facebook');
        $expired[SocialMediaConnectionController::SESSION_KEY]['started_at'] = now()->subHours(2)->getTimestamp();

        $this->withSession($expired)
            ->get(route('cms.social-media-hub.connections.callback', ['added' => 'facebook']))
            ->assertSessionHas('error', $expectedError);

        $this->assertDatabaseCount('social_media_accounts', 0);
        Http::assertNothingSent();
    }

    public function test_the_hub_offers_meta_and_the_accounts_tab_does_not_add_accounts(): void
    {
        $this->actingAsCmsUser();
        Company::factory()->create(['name' => 'Karpet Merah']);
        Company::factory()->create(['name' => 'Closed Company', 'is_active' => false]);
        $this->fakePostiz([]);

        $this->get(route('cms.social-media-hub.index'))
            ->assertOk()
            ->assertSee('data-bs-target="#socialMediaConnectModal"', false)
            ->assertSee(route('cms.social-media-hub.connections.store'), false)
            ->assertSee('Continue to Meta')
            ->assertSee('Karpet Merah')
            ->assertDontSee('Closed Company')
            ->assertDontSee(route('cms.social-media.create'), false);

        $this->get(route('cms.social-media.index'))
            ->assertOk()
            ->assertDontSee('Add Social Media')
            ->assertDontSee(route('cms.social-media.create'), false);
    }

    public function test_accounts_cannot_be_added_while_postiz_is_not_configured(): void
    {
        $this->actingAsCmsUser();
        config(['services.postiz.url' => null]);

        $this->get(route('cms.social-media-hub.index'))
            ->assertOk()
            ->assertSee('Postiz must be connected before accounts can be added.')
            ->assertDontSee('Continue to Meta');
    }

    private function actingAsCmsUser(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-cms'])->create());
    }

    /**
     * @param  list<array<string, mixed>>  $channels
     */
    private function fakePostiz(array $channels): void
    {
        Http::fake([
            self::POSTIZ_API_URL.'/integrations/connect' => Http::response(['url' => self::CONNECT_LINK], 201),
            self::POSTIZ_API_URL.'/integrations' => Http::response($channels),
            self::POSTIZ_API_URL.'/posts*' => Http::response(['posts' => []]),
        ]);
    }

    /**
     * @param  list<string>  $existingChannelIds
     * @return array<string, array{company_id: string, platform: string, account_id: ?string, existing_channel_ids: list<string>, started_at: int}>
     */
    private function waitingConnection(Company $company, string $platform, array $existingChannelIds = [], ?string $accountId = null): array
    {
        return [SocialMediaConnectionController::SESSION_KEY => [
            'company_id' => $company->id,
            'platform' => $platform,
            'account_id' => $accountId,
            'existing_channel_ids' => $existingChannelIds,
            'started_at' => now()->getTimestamp(),
        ]];
    }
}
