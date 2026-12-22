<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Position;
use App\Models\SocialMediaAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CmsSocialMediaTest extends TestCase
{
    use RefreshDatabase;

    public function test_permission_migration_grants_the_cms_menu_to_administrator_only(): void
    {
        $administrator = Position::factory()->create(['system_key' => Position::KEY_ADMINISTRATOR]);
        $staff = Position::factory()->create();
        $migration = require database_path('migrations/2026_12_17_085420_add_view_cms_permission.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, Permission::query()->where('name', 'view-cms')->count());
        $this->assertSame(1, $administrator->permissions()->where('name', 'view-cms')->count());
        $this->assertSame(0, $staff->permissions()->where('name', 'view-cms')->count());

        $migration->down();

        $this->assertSame(0, Permission::query()->where('name', 'view-cms')->count());
    }

    public function test_cms_pages_are_forbidden_without_the_cms_permission(): void
    {
        $socialMediaAccount = SocialMediaAccount::factory()->create();
        $user = User::factory()->activeEmployee(['view-settings'])->create();

        $this->actingAs($user);

        $this->get(route('cms.social-media.index'))->assertForbidden();
        $this->get(route('cms.social-media.datatable'))->assertForbidden();
        $this->get(route('cms.social-media.create'))->assertForbidden();
        $this->post(route('cms.social-media.store'), [])->assertForbidden();
        $this->put(route('cms.social-media.update', $socialMediaAccount), [])->assertForbidden();
        $this->delete(route('cms.social-media.destroy', $socialMediaAccount))->assertForbidden();
        $this->post(route('cms.social-media.disconnect', $socialMediaAccount))->assertForbidden();
        $this->assertModelExists($socialMediaAccount);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('cms.social-media.index'))->assertRedirect(route('login'));
    }

    public function test_sidebar_shows_the_cms_menu_only_with_its_permission(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-settings'])->create());
        $withoutPermission = (string) view('layouts.sidebar')->render();

        $this->actingAs(User::factory()->activeEmployee(['view-cms'])->create());
        $asCmsUser = (string) view('layouts.sidebar')->render();

        $this->assertStringNotContainsString(url('cms/social-media'), $withoutPermission);
        $this->assertStringContainsString('href="'.route('cms.social-media-hub.index').'">Social Media</a>', $asCmsUser);
        $this->assertStringNotContainsString(route('settings.companies.index'), $asCmsUser);
    }

    public function test_cms_root_redirects_to_the_social_media_hub(): void
    {
        $this->actingAsCmsUser();

        $this->get(route('cms.index'))->assertRedirect(route('cms.social-media-hub.index'));
        $this->get(route('cms.social-media.index'))
            ->assertOk()
            ->assertSee('Search social media');
    }

    public function test_datatable_lists_and_searches_accounts_with_their_company(): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create(['name' => 'Karpet Merah']);
        SocialMediaAccount::factory()->for($company)->create(['account_name' => 'Karpet Merah Official', 'username' => null]);
        SocialMediaAccount::factory()->create(['account_name' => 'Another Brand', 'platform' => SocialMediaAccount::PLATFORM_TIKTOK]);

        $this->getJson(route('cms.social-media.datatable', $this->datatableQuery()))
            ->assertOk()
            ->assertJsonPath('recordsTotal', 2);

        $this->getJson(route('cms.social-media.datatable', $this->datatableQuery('Karpet')))
            ->assertOk()
            ->assertJsonPath('recordsFiltered', 1)
            ->assertJsonPath('data.0.company.name', 'Karpet Merah')
            ->assertJsonPath('data.0.account_name', 'Karpet Merah Official')
            ->assertJsonPath('data.0.username', '-');
    }

    public function test_account_can_be_created(): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create();

        $this->get(route('cms.social-media.create'))->assertOk()->assertSee($company->name);
        $this->post(route('cms.social-media.store'), $this->validPayload($company, ['username' => '@karpetmerah.id']))
            ->assertRedirect(route('cms.social-media.index'))
            ->assertSessionHas('status');

        $socialMediaAccount = SocialMediaAccount::query()->sole();

        $this->assertTrue($socialMediaAccount->company->is($company));
        $this->assertSame('instagram', $socialMediaAccount->platform);
        $this->assertSame('karpetmerah.id', $socialMediaAccount->username);
        $this->assertTrue($socialMediaAccount->is_active);
    }

    public function test_account_can_be_updated_while_keeping_its_own_profile_link(): void
    {
        $this->actingAsCmsUser();
        $socialMediaAccount = SocialMediaAccount::factory()->create();

        $this->get(route('cms.social-media.edit', $socialMediaAccount))->assertOk()->assertSee($socialMediaAccount->url);
        $this->put(route('cms.social-media.update', $socialMediaAccount), $this->validPayload($socialMediaAccount->company, [
            'url' => $socialMediaAccount->url,
            'account_name' => 'Renamed',
            'is_active' => '0',
        ]))->assertRedirect(route('cms.social-media.index'))->assertSessionHasNoErrors();

        $socialMediaAccount->refresh();

        $this->assertSame('Renamed', $socialMediaAccount->account_name);
        $this->assertFalse($socialMediaAccount->is_active);
    }

    public function test_edit_form_keeps_an_inactive_company_selectable(): void
    {
        $this->actingAsCmsUser();
        $inactiveCompany = Company::factory()->create(['name' => 'Closed Company', 'is_active' => false]);
        $socialMediaAccount = SocialMediaAccount::factory()->for($inactiveCompany)->create();

        $this->get(route('cms.social-media.edit', $socialMediaAccount))->assertOk()->assertSee('Closed Company');
        $this->get(route('cms.social-media.create'))->assertOk()->assertDontSee('Closed Company');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'missing company' => [['company_id' => ''], 'company_id'],
            'unknown company' => [['company_id' => 'unknown'], 'company_id'],
            'unknown platform' => [['platform' => 'friendster'], 'platform'],
            'missing account name' => [['account_name' => ''], 'account_name'],
            'profile link without scheme' => [['url' => 'instagram.com/brand'], 'url'],
            'script profile link' => [['url' => 'javascript:alert(1)'], 'url'],
            'duplicate profile link' => [['url' => 'https://www.instagram.com/taken'], 'url'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidPayloads')]
    public function test_invalid_accounts_are_rejected(array $overrides, string $invalidField): void
    {
        $this->actingAsCmsUser();
        SocialMediaAccount::factory()->create(['url' => 'https://www.instagram.com/taken']);

        $this->post(route('cms.social-media.store'), $this->validPayload(Company::factory()->create(), $overrides))
            ->assertSessionHasErrors($invalidField);

        $this->assertSame(1, SocialMediaAccount::query()->count());
    }

    public function test_the_profile_link_can_be_left_empty(): void
    {
        $this->actingAsCmsUser();
        $socialMediaAccount = SocialMediaAccount::factory()->create();
        SocialMediaAccount::factory()->create(['url' => null]);

        $this->put(route('cms.social-media.update', $socialMediaAccount), [
            ...$this->validPayload($socialMediaAccount->company, ['account_name' => $socialMediaAccount->account_name]),
            'url' => '',
        ])->assertSessionHasNoErrors();

        $this->assertNull($socialMediaAccount->refresh()->url);
    }

    public function test_account_can_be_deleted_from_the_table(): void
    {
        $this->actingAsCmsUser();
        $this->configurePostiz();
        $socialMediaAccount = SocialMediaAccount::factory()->create();

        $this->deleteJson(route('cms.social-media.destroy', $socialMediaAccount))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Social media account has been deleted.');

        $this->assertModelMissing($socialMediaAccount);
        Http::assertNothingSent();
    }

    public function test_deleting_a_linked_account_disconnects_its_postiz_channel(): void
    {
        $this->actingAsCmsUser();
        $this->fakePostizChannels();
        Http::fake(['postiz.test/api/public/v1/integrations/channel-ig' => Http::response(['id' => 'channel-ig'])]);
        $socialMediaAccount = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-ig']);

        $this->get(route('cms.social-media.index'))->assertOk()->assertSee('Delete and disconnect');

        $this->deleteJson(route('cms.social-media.destroy', $socialMediaAccount))
            ->assertOk()
            ->assertJsonPath('message', 'Social media account has been deleted and disconnected from Postiz.');

        $this->assertModelMissing($socialMediaAccount);
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://postiz.test/api/public/v1/integrations/channel-ig');
    }

    public function test_an_account_whose_channel_is_gone_from_postiz_is_still_deleted(): void
    {
        $this->actingAsCmsUser();
        $this->fakePostizChannels();
        $socialMediaAccount = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-removed']);

        $this->deleteJson(route('cms.social-media.destroy', $socialMediaAccount))->assertOk();

        $this->assertModelMissing($socialMediaAccount);
        Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE');
    }

    public function test_disconnecting_keeps_the_account_and_releases_its_postiz_channel(): void
    {
        $this->actingAsCmsUser();
        $this->fakePostizChannels();
        Http::fake(['postiz.test/api/public/v1/integrations/channel-ig' => Http::response(['id' => 'channel-ig'])]);
        $socialMediaAccount = SocialMediaAccount::factory()->create(['account_name' => 'Karpet IG', 'postiz_integration_id' => 'channel-ig']);

        $this->get(route('cms.social-media.index'))
            ->assertOk()
            ->assertSee(json_encode(route('cms.social-media.disconnect', ['socialMediaAccount' => '__ID__'])), false)
            ->assertSee(json_encode(route('cms.social-media.connect', ['socialMediaAccount' => '__ID__'])), false)
            ->assertSee('Connect to Meta');

        $this->postJson(route('cms.social-media.disconnect', $socialMediaAccount))
            ->assertOk()
            ->assertJsonPath('message', 'Karpet IG has been disconnected. It stays here, so you can connect it again with Connect to Meta.');

        $this->assertNull($socialMediaAccount->refresh()->postiz_integration_id);
        $this->assertSame('Karpet IG', $socialMediaAccount->account_name);
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://postiz.test/api/public/v1/integrations/channel-ig');
    }

    public function test_an_account_that_is_not_connected_cannot_be_disconnected(): void
    {
        $this->actingAsCmsUser();
        $this->configurePostiz();
        $socialMediaAccount = SocialMediaAccount::factory()->create();

        $this->postJson(route('cms.social-media.disconnect', $socialMediaAccount))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This account is not connected.');

        Http::assertNothingSent();
    }

    public function test_a_failed_disconnect_keeps_the_account_connected(): void
    {
        $this->actingAsCmsUser();
        $this->configurePostiz();
        Http::fake(['postiz.test/*' => Http::failedConnection()]);
        $socialMediaAccount = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-ig']);

        $this->postJson(route('cms.social-media.disconnect', $socialMediaAccount))
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, 'The account could not be disconnected from Postiz.'));

        $this->assertSame('channel-ig', $socialMediaAccount->refresh()->postiz_integration_id);
    }

    /**
     * @return array<string, array{string, int|null}>
     */
    public static function failedDisconnections(): array
    {
        return [
            'Postiz unreachable' => ['postiz.test/*', null],
            'Postiz refuses the delete' => ['postiz.test/api/public/v1/integrations/channel-ig', 500],
        ];
    }

    #[DataProvider('failedDisconnections')]
    public function test_a_linked_account_stays_when_its_channel_cannot_be_disconnected(string $failingUrl, ?int $status): void
    {
        $this->actingAsCmsUser();
        $this->configurePostiz();
        Http::fake([
            $failingUrl => $status === null ? Http::failedConnection() : Http::response(['message' => 'Internal server error'], $status),
            'postiz.test/api/public/v1/integrations' => Http::response([['id' => 'channel-ig', 'name' => 'Karpet IG', 'identifier' => 'instagram']]),
        ]);
        $socialMediaAccount = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-ig']);

        $this->deleteJson(route('cms.social-media.destroy', $socialMediaAccount))
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', fn (string $message): bool => str_starts_with($message, 'The account was not deleted because it could not be disconnected from Postiz.'));

        $this->assertModelExists($socialMediaAccount);
    }

    public function test_company_with_social_media_accounts_cannot_be_deleted(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-settings'])->create());
        $socialMediaAccount = SocialMediaAccount::factory()->create();

        $this->deleteJson(route('settings.companies.destroy', $socialMediaAccount->company))
            ->assertUnprocessable()
            ->assertJsonPath('success', false);

        $this->assertModelExists($socialMediaAccount->company);
    }

    public function test_form_explains_when_postiz_is_not_configured(): void
    {
        Http::preventStrayRequests();
        $this->actingAsCmsUser();

        $this->get(route('cms.social-media.create'))
            ->assertOk()
            ->assertSee('Postiz is not configured yet, so this account cannot be linked for auto posting.')
            ->assertDontSee('name="postiz_integration_id"', false);
    }

    public function test_form_lists_postiz_channels_and_saves_the_chosen_link(): void
    {
        $this->actingAsCmsUser();
        $this->fakePostizChannels();
        $company = Company::factory()->create();

        $this->get(route('cms.social-media.create'))
            ->assertOk()
            ->assertSee('Karpet IG (instagram)')
            ->assertSee('Old X (x) - disabled in Postiz');

        $this->post(route('cms.social-media.store'), $this->validPayload($company, ['postiz_integration_id' => 'channel-ig']))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('cms.social-media.index'));

        $this->assertSame('channel-ig', SocialMediaAccount::query()->sole()->postiz_integration_id);
    }

    public function test_a_postiz_channel_can_only_be_linked_to_one_account(): void
    {
        $this->actingAsCmsUser();
        $linkedAccount = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-ig']);
        $company = Company::factory()->create();

        $this->post(route('cms.social-media.store'), $this->validPayload($company, ['postiz_integration_id' => 'channel-ig']))
            ->assertSessionHasErrors(['postiz_integration_id' => 'This Postiz channel is already linked to another account.']);

        $this->put(route('cms.social-media.update', $linkedAccount), $this->validPayload($linkedAccount->company, [
            'url' => $linkedAccount->url,
            'postiz_integration_id' => 'channel-ig',
        ]))->assertSessionHasNoErrors();
    }

    public function test_the_link_can_be_removed(): void
    {
        $this->actingAsCmsUser();
        $socialMediaAccount = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-ig']);

        $this->put(route('cms.social-media.update', $socialMediaAccount), $this->validPayload($socialMediaAccount->company, [
            'url' => $socialMediaAccount->url,
            'postiz_integration_id' => '',
        ]))->assertSessionHasNoErrors();

        $this->assertNull($socialMediaAccount->refresh()->postiz_integration_id);
    }

    public function test_form_keeps_the_link_when_postiz_is_unreachable(): void
    {
        $this->actingAsCmsUser();
        $this->configurePostiz();
        Http::fake(['postiz.test/*' => Http::failedConnection()]);
        $socialMediaAccount = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-ig']);

        $this->get(route('cms.social-media.edit', $socialMediaAccount))
            ->assertOk()
            ->assertSee('Postiz could not be reached.')
            ->assertSee('The current link is kept.')
            ->assertDontSee('name="postiz_integration_id"', false);

        $this->put(route('cms.social-media.update', $socialMediaAccount), $this->validPayload($socialMediaAccount->company, [
            'url' => $socialMediaAccount->url,
        ]))->assertSessionHasNoErrors();

        $this->assertSame('channel-ig', $socialMediaAccount->refresh()->postiz_integration_id);
    }

    public function test_edit_keeps_a_channel_that_was_removed_from_postiz_selected(): void
    {
        $this->actingAsCmsUser();
        $this->fakePostizChannels();
        $socialMediaAccount = SocialMediaAccount::factory()->create(['postiz_integration_id' => 'channel-removed']);

        $this->get(route('cms.social-media.edit', $socialMediaAccount))
            ->assertOk()
            ->assertSee('<option value="channel-removed" selected>channel-removed (no longer in Postiz)</option>', false);
    }

    private function actingAsCmsUser(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-cms'])->create());
    }

    private function configurePostiz(): void
    {
        Http::preventStrayRequests();
        config([
            'services.postiz.url' => 'https://postiz.test/api/public/v1',
            'services.postiz.key' => 'secret-key',
        ]);
    }

    private function fakePostizChannels(): void
    {
        $this->configurePostiz();
        Http::fake(['postiz.test/api/public/v1/integrations' => Http::response([
            ['id' => 'channel-ig', 'name' => 'Karpet IG', 'identifier' => 'instagram', 'disabled' => false],
            ['id' => 'channel-x', 'name' => 'Old X', 'identifier' => 'x', 'disabled' => true],
        ])]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validPayload(Company $company, array $overrides = []): array
    {
        return [
            'company_id' => $company->id,
            'platform' => SocialMediaAccount::PLATFORM_INSTAGRAM,
            'account_name' => 'Karpet Merah',
            'username' => 'karpetmerah.id',
            'url' => 'https://www.instagram.com/karpetmerah.id',
            'notes' => null,
            'is_active' => '1',
            ...$overrides,
        ];
    }

    /**
     * The request DataTables sends for the searchable columns of the social media table.
     *
     * @return array<string, mixed>
     */
    private function datatableQuery(string $search = ''): array
    {
        $columns = array_map(static fn (string $column): array => [
            'data' => $column,
            'name' => $column,
            'searchable' => 'true',
            'orderable' => 'true',
            'search' => ['value' => '', 'regex' => 'false'],
        ], ['company.name', 'platform', 'account_name', 'username', 'url']);

        return [
            'draw' => 1,
            'start' => 0,
            'length' => 10,
            'columns' => $columns,
            'order' => [['column' => 0, 'dir' => 'asc']],
            'search' => ['value' => $search, 'regex' => 'false'],
        ];
    }
}
