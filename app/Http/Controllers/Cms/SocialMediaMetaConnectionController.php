<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Http\Requests\Cms\SocialMediaConnectionRequest;
use App\Models\Company;
use App\Models\SocialMediaAccount;
use App\Models\SocialMediaChannel;
use App\Services\Meta\MetaAccountFinder;
use App\Services\Meta\MetaException;
use App\Services\Meta\MetaGraphClient;
use App\Services\Meta\MetaStatsRecorder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Connects Facebook Pages and Instagram accounts by signing in to Meta from the CMS itself, without a Postiz server.
 */
class SocialMediaMetaConnectionController extends Controller
{
    /**
     * Session key of the connection that is waiting for the browser to come back from Meta.
     */
    public const SESSION_KEY = 'cms.social_media_meta_connection';

    private const LIFETIME_SECONDS = 3600;

    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly MetaAccountFinder $finder,
    ) {}

    /**
     * Remember what is being connected and send the browser to the Meta sign-in.
     */
    public function start(Request $request, string $companyId, string $platform, ?string $accountId = null): RedirectResponse
    {
        $state = Str::random(40);

        try {
            $loginUrl = $this->graph->loginUrl(self::callbackUrl(), $state, MetaAccountFinder::scopes($platform));
        } catch (MetaException $exception) {
            return $this->back($accountId)->with('error', $exception->getMessage());
        }

        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'company_id' => $companyId,
            'platform' => $platform,
            'account_id' => $accountId,
            'started_at' => now()->getTimestamp(),
        ]);

        return redirect()->away($loginUrl);
    }

    /**
     * Where Meta returns the browser. One available account is connected right away; with several, the person chooses.
     */
    public function callback(Request $request): RedirectResponse
    {
        $connection = $this->connection($request->session()->pull(self::SESSION_KEY));

        if ($connection === null || ! hash_equals($connection['state'], $request->string('state')->toString())) {
            return $this->expired();
        }

        $back = $this->back($connection['account_id']);

        if (! $request->filled('code')) {
            return $back->with('error', $request->string('error_reason')->toString() === 'user_denied' || ! $request->filled('error_description')
                ? 'The connection was cancelled. Nothing was changed.'
                : 'Meta did not connect the account: '.Str::limit($request->string('error_description')->toString(), 200));
        }

        try {
            $userToken = $this->graph->userToken($request->string('code')->toString(), self::callbackUrl());
            $foundAccounts = $this->finder->accounts($connection['platform'], $userToken);
        } catch (MetaException $exception) {
            return $back->with('error', $exception->getMessage());
        }

        if ($foundAccounts === []) {
            return $back->with('error', $connection['platform'] === SocialMediaAccount::PLATFORM_INSTAGRAM
                ? 'Meta returned no Instagram account. It must be a Business or Creator account linked to a Facebook Page you allowed during sign-in.'
                : 'Meta returned no Facebook Page. Allow at least one Page you manage during sign-in.');
        }

        $availableAccounts = $this->withoutLinked($connection['platform'], $foundAccounts);

        if ($availableAccounts === []) {
            return $back->with('status', 'Everything you allowed was already connected. The access to Meta has been renewed.');
        }

        if (count($availableAccounts) === 1) {
            return $this->connect($connection, $availableAccounts[0]);
        }

        $request->session()->put(self::SESSION_KEY, [...$connection, 'accounts' => Crypt::encrypt($availableAccounts)]);

        return redirect()->route('cms.social-media-hub.connections.meta.choose');
    }

    public function choose(Request $request): View|RedirectResponse
    {
        $connection = $this->connection($request->session()->get(self::SESSION_KEY));

        if ($connection === null || ! isset($connection['accounts'])) {
            return $this->expired();
        }

        return view('cms.social-media-hub.choose-account', [
            'pageTitle' => 'Choose Account',
            'platform' => SocialMediaAccount::platformOptions()[$connection['platform']],
            'accounts' => array_map(
                fn (array $account): array => collect($account)->except('access_token')->all(),
                Crypt::decrypt($connection['accounts']),
            ),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $connection = $this->connection($request->session()->get(self::SESSION_KEY));

        if ($connection === null || ! isset($connection['accounts'])) {
            return $this->expired();
        }

        $account = collect(Crypt::decrypt($connection['accounts']))->firstWhere('external_id', $request->string('external_id')->toString());

        if ($account === null) {
            return redirect()->route('cms.social-media-hub.connections.meta.choose')->withErrors(['external_id' => 'Choose one account from the list.']);
        }

        $request->session()->forget(self::SESSION_KEY);

        return $this->connect($connection, $account);
    }

    /**
     * The address to register in the Meta app under Valid OAuth Redirect URIs.
     */
    private static function callbackUrl(): string
    {
        return route('cms.social-media-hub.connections.meta.callback');
    }

    /**
     * Save the channel and link it to the account being reconnected, or to a new account for the chosen company.
     *
     * @param  array{company_id: string, platform: string, account_id: ?string}  $connection
     * @param  array{external_id: string, page_id: string, name: string, username: ?string, picture: ?string, access_token: string}  $found
     */
    private function connect(array $connection, array $found): RedirectResponse
    {
        $back = $this->back($connection['account_id']);
        $profileUrl = $this->profileUrl($connection['platform'], $found);
        $isUrlFree = SocialMediaAccount::query()->where('url', $profileUrl)->doesntExist();

        if ($connection['account_id'] !== null) {
            $account = SocialMediaAccount::query()->find($connection['account_id']);

            if ($account === null) {
                return $back->with('error', 'The account no longer exists, so the connection was not saved.');
            }

            if ($account->isLinkedToPostiz()) {
                return $back->with('error', $account->account_name.' is already connected.');
            }

            DB::transaction(fn (): bool => $account->update([
                'postiz_integration_id' => $this->saveChannel($connection['platform'], $found)->id,
                'username' => $account->username ?: $found['username'],
                'url' => $account->url ?: ($isUrlFree ? $profileUrl : null),
            ]));

            return $back->with('status', $account->account_name.' is connected again.');
        }

        $company = Company::query()->find($connection['company_id']);

        if ($company === null) {
            return $back->with('error', 'The chosen company no longer exists. No account was added.');
        }

        DB::transaction(fn (): SocialMediaAccount => SocialMediaAccount::query()->create([
            'company_id' => $company->id,
            'platform' => $connection['platform'],
            'account_name' => $found['name'],
            'username' => $found['username'],
            'url' => $isUrlFree ? $profileUrl : null,
            'postiz_integration_id' => $this->saveChannel($connection['platform'], $found)->id,
            'is_active' => true,
        ]));

        return $back->with('status', $found['name'].' has been added for '.$company->name.'.');
    }

    /**
     * Accounts no CMS account uses yet. Those already in use get the new access, which also repairs an expired connection.
     *
     * @param  list<array{external_id: string, page_id: string, name: string, username: ?string, picture: ?string, access_token: string}>  $foundAccounts
     * @return list<array{external_id: string, page_id: string, name: string, username: ?string, picture: ?string, access_token: string}>
     */
    private function withoutLinked(string $platform, array $foundAccounts): array
    {
        $linkedExternalIds = SocialMediaChannel::query()
            ->where('platform', $platform)
            ->whereIn('id', SocialMediaAccount::query()->whereNotNull('postiz_integration_id')->select('postiz_integration_id'))
            ->pluck('external_id')
            ->all();
        [$linked, $available] = collect($foundAccounts)
            ->partition(fn (array $account): bool => in_array($account['external_id'], $linkedExternalIds, true));
        $linked->each(fn (array $account): SocialMediaChannel => $this->saveChannel($platform, $account));

        return $available->values()->all();
    }

    /**
     * @param  array{external_id: string, page_id: string, name: string, username: ?string, picture: ?string, access_token: string}  $found
     */
    private function saveChannel(string $platform, array $found): SocialMediaChannel
    {
        MetaStatsRecorder::requestRefresh();

        return SocialMediaChannel::query()->updateOrCreate(
            ['platform' => $platform, 'external_id' => $found['external_id']],
            [...collect($found)->except('external_id')->all(), 'needs_reconnect' => false],
        );
    }

    /**
     * @param  array{external_id: string, username: ?string}  $found
     */
    private function profileUrl(string $platform, array $found): ?string
    {
        if ($platform === SocialMediaAccount::PLATFORM_FACEBOOK) {
            return 'https://www.facebook.com/'.rawurlencode($found['username'] ?? $found['external_id']);
        }

        return $found['username'] === null ? null : 'https://www.instagram.com/'.rawurlencode($found['username']);
    }

    /**
     * The stored connection, unless it is missing, damaged or too old.
     *
     * @return array{state: string, company_id: string, platform: string, account_id: ?string, started_at: int, accounts?: string}|null
     */
    private function connection(mixed $connection): ?array
    {
        $isValid = is_array($connection)
            && is_string($connection['state'] ?? null)
            && is_string($connection['company_id'] ?? null)
            && array_key_exists($connection['platform'] ?? null, SocialMediaConnectionRequest::PLATFORMS)
            && array_key_exists('account_id', $connection)
            && is_int($connection['started_at'] ?? null)
            && now()->getTimestamp() - $connection['started_at'] <= self::LIFETIME_SECONDS;

        return $isValid ? $connection : null;
    }

    private function expired(): RedirectResponse
    {
        return $this->back(null)->with('error', 'This connection was not started here or has expired. Click Add Social Media to try again.');
    }

    /**
     * New accounts are added from the Hub; existing ones are reconnected from the Accounts tab.
     */
    private function back(?string $accountId): RedirectResponse
    {
        return redirect()->route($accountId === null ? 'cms.social-media-hub.index' : 'cms.social-media.index');
    }
}
