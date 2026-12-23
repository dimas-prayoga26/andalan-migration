<?php

namespace Tests\Feature;

use App\Http\Controllers\Cms\SocialMediaMetaConnectionController;
use App\Models\Company;
use App\Models\SocialMediaAccount;
use App\Models\SocialMediaChannel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CmsMetaConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const GRAPH = 'https://graph.facebook.com/v27.0';

    private Company $company;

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
        $this->company = Company::factory()->create(['name' => 'RNB', 'is_active' => true]);
        $this->actingAs(User::factory()->activeEmployee(['view-cms'])->create());
    }

    public function test_adding_an_account_goes_straight_to_the_meta_sign_in(): void
    {
        $location = $this->startConnection('instagram')->headers->get('Location');
        parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://www.facebook.com/v27.0/dialog/oauth?', (string) $location);
        $this->assertSame('app-1', $query['client_id']);
        $this->assertSame(route('cms.social-media-hub.connections.meta.callback'), $query['redirect_uri']);
        $this->assertStringContainsString('instagram_content_publish', $query['scope']);
        $this->assertStringContainsString('instagram_manage_contents', $query['scope']);
        $this->assertStringNotContainsString('app-secret', (string) $location);
        Http::assertNothingSent();
    }

    public function test_the_only_available_page_is_connected_right_away(): void
    {
        $this->startConnection('facebook');
        $this->fakeMeta([$this->page('100', 'RNB Management')]);

        $this->returnFromMeta()->assertRedirect(route('cms.social-media-hub.index'))->assertSessionHas('status', 'RNB Management has been added for RNB.');

        $channel = SocialMediaChannel::query()->sole();
        $account = SocialMediaAccount::query()->sole();
        $this->assertSame(['facebook', '100', 'token-100'], [$channel->platform, $channel->external_id, $channel->access_token]);
        $this->assertSame([$channel->id, $this->company->id], [$account->postiz_integration_id, $account->company_id]);
        $this->returnFromMeta()->assertSessionHas('error');
    }

    public function test_a_choice_is_offered_when_several_accounts_are_available(): void
    {
        $this->startConnection('instagram');
        $this->fakeMeta([
            $this->page('100', 'Page A', ['id' => '900', 'name' => 'RNB Event', 'username' => 'rnb.event']),
            $this->page('200', 'Page B', ['id' => '901', 'username' => 'rnb.food']),
            $this->page('300', 'Page without Instagram'),
        ]);

        $this->returnFromMeta()->assertRedirect(route('cms.social-media-hub.connections.meta.choose'));
        $this->get(route('cms.social-media-hub.connections.meta.choose'))->assertOk()
            ->assertSee('RNB Event')->assertSee('rnb.food')->assertDontSee('Page without Instagram')->assertDontSee('token-100');
        $this->assertStringNotContainsString('token-100', json_encode(session(SocialMediaMetaConnectionController::SESSION_KEY)));

        $this->post(route('cms.social-media-hub.connections.meta.store'), ['external_id' => '999'])->assertSessionHasErrors('external_id');
        $this->post(route('cms.social-media-hub.connections.meta.store'), ['external_id' => '901'])->assertSessionHas('status');

        $this->assertDatabaseHas('social_media_channels', ['platform' => 'instagram', 'external_id' => '901', 'page_id' => '200']);
        $this->assertDatabaseHas('social_media_accounts', ['username' => 'rnb.food', 'url' => 'https://www.instagram.com/rnb.food']);
        $this->assertDatabaseCount('social_media_channels', 1);
    }

    public function test_signing_in_again_renews_an_expired_connection(): void
    {
        $channel = SocialMediaChannel::factory()->create(['external_id' => '100', 'access_token' => 'old', 'needs_reconnect' => true]);
        SocialMediaAccount::factory()->create(['platform' => 'facebook', 'postiz_integration_id' => $channel->id]);
        $this->startConnection('facebook');
        $this->fakeMeta([$this->page('100', 'RNB Management')]);

        $this->returnFromMeta()->assertSessionHas('status');

        $channel->refresh();
        $this->assertFalse($channel->needs_reconnect);
        $this->assertSame('token-100', $channel->access_token);
        $this->assertDatabaseCount('social_media_accounts', 1);
    }

    public function test_an_account_can_be_disconnected_and_connected_again(): void
    {
        $channel = SocialMediaChannel::factory()->create(['external_id' => '100']);
        $account = SocialMediaAccount::factory()->create(['platform' => 'facebook', 'account_name' => 'RNB', 'postiz_integration_id' => $channel->id]);

        $this->postJson(route('cms.social-media.disconnect', $account))->assertOk();
        $this->assertDatabaseCount('social_media_channels', 0);

        $this->post(route('cms.social-media.connect', $account))->assertRedirectContains('https://www.facebook.com/');
        $this->fakeMeta([$this->page('100', 'RNB Management')]);
        $this->returnFromMeta()->assertRedirect(route('cms.social-media.index'))->assertSessionHas('status', 'RNB is connected again.');
        $this->assertSame(SocialMediaChannel::query()->sole()->id, $account->refresh()->postiz_integration_id);
    }

    public function test_a_wrong_state_or_a_cancelled_sign_in_changes_nothing(): void
    {
        $this->startConnection('facebook');
        $this->get(route('cms.social-media-hub.connections.meta.callback', ['state' => 'wrong', 'code' => 'code-1']))->assertSessionHas('error');

        $this->startConnection('facebook');
        $this->get(route('cms.social-media-hub.connections.meta.callback', [
            'state' => session(SocialMediaMetaConnectionController::SESSION_KEY)['state'],
            'error' => 'access_denied',
            'error_reason' => 'user_denied',
        ]))->assertSessionHas('error', 'The connection was cancelled. Nothing was changed.');

        Http::assertNothingSent();
        $this->assertDatabaseCount('social_media_accounts', 0);
    }

    private function startConnection(string $platform): TestResponse
    {
        return $this->post(route('cms.social-media-hub.connections.store'), ['company_id' => $this->company->id, 'platform' => $platform])->assertRedirect();
    }

    private function returnFromMeta(): TestResponse
    {
        return $this->get(route('cms.social-media-hub.connections.meta.callback', [
            'state' => session(SocialMediaMetaConnectionController::SESSION_KEY)['state'] ?? 'none',
            'code' => 'code-1',
        ]));
    }

    /**
     * @param  list<array<string, mixed>>  $pages
     */
    private function fakeMeta(array $pages): void
    {
        Http::fake([
            self::GRAPH.'/oauth/access_token*' => Http::sequence()->push(['access_token' => 'short'])->push(['access_token' => 'long']),
            self::GRAPH.'/me/accounts*' => Http::response(['data' => $pages]),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $instagram
     * @return array<string, mixed>
     */
    private function page(string $id, string $name, ?array $instagram = null): array
    {
        return array_filter(['id' => $id, 'name' => $name, 'access_token' => "token-{$id}", 'instagram_business_account' => $instagram]);
    }
}
