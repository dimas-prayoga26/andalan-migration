<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Http\Requests\Cms\SocialMediaConnectionRequest;
use App\Models\Company;
use App\Models\SocialMediaAccount;
use App\Services\Meta\MetaGateway;
use App\Services\Postiz\PostizClient;
use App\Services\Postiz\PostizException;
use App\Services\SocialMedia\SocialMediaGateway;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Adds social media accounts by signing in to Meta. Without the "meta" driver Postiz runs the sign-in and keeps the access, so the account can be posted to right away.
 */
class SocialMediaConnectionController extends Controller
{
    /**
     * Session key of the connection that is waiting for the browser to come back from Meta.
     */
    public const SESSION_KEY = 'cms.social_media_connection';

    /**
     * Seconds a started connection stays valid, the lifetime of the Postiz link.
     */
    private const LIFETIME_SECONDS = 3600;

    public function __construct(
        private readonly SocialMediaGateway $gateway,
        private readonly PostizClient $postiz,
    ) {}

    /**
     * Connect a new account: send the browser to Meta through a Postiz link that brings it back to the callback.
     */
    public function store(SocialMediaConnectionRequest $request): RedirectResponse
    {
        return $this->startConnection($request, $request->string('company_id')->toString(), $request->string('platform')->toString());
    }

    /**
     * Connect an account the CMS keeps but that is not connected, such as one that was disconnected earlier.
     */
    public function reconnect(Request $request, SocialMediaAccount $socialMediaAccount): RedirectResponse
    {
        $accounts = redirect()->route('cms.social-media.index');

        if ($socialMediaAccount->isLinkedToPostiz()) {
            return $accounts->with('error', $socialMediaAccount->account_name.' is already connected.');
        }

        if (! array_key_exists($socialMediaAccount->platform, SocialMediaConnectionRequest::PLATFORMS)) {
            return $accounts->with('error', 'Only Facebook Pages and Instagram accounts can be connected through Meta.');
        }

        return $this->startConnection($request, (string) $socialMediaAccount->company_id, $socialMediaAccount->platform, (string) $socialMediaAccount->getKey());
    }

    /**
     * Where Postiz returns the browser: add the newly connected channel as an account, or link it to the account being reconnected.
     */
    public function callback(Request $request): RedirectResponse
    {
        $connection = $request->session()->pull(self::SESSION_KEY);

        if (! $this->isWaiting($connection)) {
            return redirect()->route('cms.social-media-hub.index')
                ->with('error', 'This connection was not started here or has expired. Click Add Social Media to try again.');
        }

        $accountId = $connection['account_id'] ?? null;
        $back = redirect()->route($this->returnRoute($accountId));

        if (! $request->filled('added')) {
            return $back->with('error', $request->filled('msg')
                ? 'Meta did not connect the account: '.Str::limit($request->string('msg')->toString(), 200)
                : 'The connection was cancelled. Nothing was changed.');
        }

        $integration = SocialMediaConnectionRequest::PLATFORMS[$connection['platform']]['integration'];

        try {
            $newChannels = $this->newChannels($integration, $connection['existing_channel_ids']);
        } catch (PostizException $exception) {
            return $back->with('error', $exception->getMessage());
        }

        if ($newChannels->isEmpty()) {
            return $back->with('error', 'This account was already connected, so nothing new was added. Check the Accounts tab.');
        }

        if ($accountId !== null) {
            return $this->linkAccount($back, $accountId, $newChannels->first());
        }

        $company = Company::query()->find($connection['company_id']);

        if ($company === null) {
            return $back->with('error', 'The chosen company no longer exists. No account was added.');
        }

        $accounts = $newChannels->map(fn (array $channel): SocialMediaAccount => $this->createAccount($company, $connection['platform'], $channel));

        return $back->with('status', $accounts->pluck('account_name')->join(', ', ' and ').' has been added for '.$company->name.'.');
    }

    /**
     * Remember what is being connected, then send the browser to Meta, directly or through a Postiz link.
     */
    private function startConnection(Request $request, string $companyId, string $platform, ?string $accountId = null): RedirectResponse
    {
        if ($this->gateway instanceof MetaGateway) {
            return app(SocialMediaMetaConnectionController::class)->start($request, $companyId, $platform, $accountId);
        }

        try {
            $existingChannelIds = array_column($this->postiz->integrations(), 'id');
            $link = $this->postiz->connectLink(
                SocialMediaConnectionRequest::PLATFORMS[$platform]['integration'],
                route('cms.social-media-hub.connections.callback'),
            );
        } catch (PostizException $exception) {
            return redirect()->route($this->returnRoute($accountId))->with('error', $exception->getMessage());
        }

        $request->session()->put(self::SESSION_KEY, [
            'company_id' => $companyId,
            'platform' => $platform,
            'account_id' => $accountId,
            'existing_channel_ids' => $existingChannelIds,
            'started_at' => now()->getTimestamp(),
        ]);

        return redirect()->away($link);
    }

    /**
     * New accounts are added from the Hub; existing ones are reconnected from the Accounts tab.
     */
    private function returnRoute(?string $accountId): string
    {
        return $accountId === null ? 'cms.social-media-hub.index' : 'cms.social-media.index';
    }

    /**
     * Link the connected channel to the account being reconnected. The account keeps its details; only missing ones are filled in.
     *
     * @param  array{id: string, name: string, identifier: string, picture: ?string, profile: ?string, disabled: bool}  $channel
     */
    private function linkAccount(RedirectResponse $back, string $accountId, array $channel): RedirectResponse
    {
        $account = SocialMediaAccount::query()->find($accountId);

        if ($account === null) {
            return $back->with('error', 'The account no longer exists, so the connection was not saved.');
        }

        if ($account->isLinkedToPostiz()) {
            return $back->with('error', $account->account_name.' is already connected.');
        }

        $username = $channel['profile'] !== null ? ltrim($channel['profile'], '@') : null;
        $profileUrl = $this->profileUrl($account->platform, $channel['profile']);

        $account->update([
            'postiz_integration_id' => $channel['id'],
            'username' => $account->username ?: $username,
            'url' => $account->url ?: ($profileUrl !== null && SocialMediaAccount::query()->where('url', $profileUrl)->doesntExist() ? $profileUrl : null),
        ]);

        return $back->with('status', $account->account_name.' is connected again.');
    }

    /**
     * @phpstan-assert-if-true array{company_id: string, platform: string, account_id?: string|null, existing_channel_ids: list<string>, started_at: int} $connection
     */
    private function isWaiting(mixed $connection): bool
    {
        return is_array($connection)
            && is_string($connection['company_id'] ?? null)
            && array_key_exists($connection['platform'] ?? null, SocialMediaConnectionRequest::PLATFORMS)
            && is_string($connection['account_id'] ?? '')
            && is_array($connection['existing_channel_ids'] ?? null)
            && is_int($connection['started_at'] ?? null)
            && now()->getTimestamp() - $connection['started_at'] <= self::LIFETIME_SECONDS;
    }

    /**
     * Channels of the connected type that appeared in Postiz during this connection and no account links to yet.
     *
     * @param  list<string>  $existingChannelIds
     * @return Collection<int, array{id: string, name: string, identifier: string, picture: ?string, profile: ?string, disabled: bool}>
     */
    private function newChannels(string $integration, array $existingChannelIds): Collection
    {
        $linkedChannelIds = SocialMediaAccount::query()->whereNotNull('postiz_integration_id')->pluck('postiz_integration_id')->all();

        return collect($this->postiz->integrations())
            ->filter(fn (array $channel): bool => $channel['identifier'] === $integration
                && ! in_array($channel['id'], $existingChannelIds, true)
                && ! in_array($channel['id'], $linkedChannelIds, true))
            ->values();
    }

    /**
     * @param  array{id: string, name: string, identifier: string, picture: ?string, profile: ?string, disabled: bool}  $channel
     */
    private function createAccount(Company $company, string $platform, array $channel): SocialMediaAccount
    {
        $profileUrl = $this->profileUrl($platform, $channel['profile']);

        return SocialMediaAccount::query()->create([
            'company_id' => $company->id,
            'platform' => $platform,
            'account_name' => $channel['name'],
            'username' => $channel['profile'] !== null ? ltrim($channel['profile'], '@') : null,
            'url' => $profileUrl !== null && SocialMediaAccount::query()->where('url', $profileUrl)->doesntExist() ? $profileUrl : null,
            'postiz_integration_id' => $channel['id'],
            'is_active' => ! $channel['disabled'],
        ]);
    }

    /**
     * The public profile address, when Postiz knows the username. Facebook Pages usually come without one.
     */
    private function profileUrl(string $platform, ?string $profile): ?string
    {
        $username = $profile !== null ? rawurlencode(ltrim($profile, '@')) : '';

        if ($username === '') {
            return null;
        }

        return match ($platform) {
            SocialMediaAccount::PLATFORM_INSTAGRAM => 'https://www.instagram.com/'.$username,
            SocialMediaAccount::PLATFORM_FACEBOOK => 'https://www.facebook.com/'.$username,
            default => null,
        };
    }
}
