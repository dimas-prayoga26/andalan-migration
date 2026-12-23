<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Http\Requests\Cms\SocialMediaConnectionRequest;
use App\Models\Company;
use App\Models\SocialMediaAccount;
use App\Services\Meta\MetaAccountCharts;
use App\Services\Meta\MetaGateway;
use App\Services\Postiz\PostizClient;
use App\Services\SocialMedia\SocialMediaException;
use App\Services\SocialMedia\SocialMediaGateway;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class SocialMediaHubController extends Controller
{
    /**
     * Periods, in days, that the analytics page can show.
     */
    public const ANALYTICS_PERIODS = [7, 30, 90];

    public function __construct(private readonly SocialMediaGateway $gateway) {}

    /**
     * One-page overview of every company's social media accounts, optionally narrowed to one company or platform.
     */
    public function index(Request $request): View
    {
        $platformOptions = SocialMediaAccount::platformOptions();
        $companies = $this->companiesWithAccounts();
        $selectedCompanyId = $this->selectedCompanyId($request, $companies);
        $selectedPlatform = $this->selectedPlatform($request, $platformOptions);
        $accounts = $this->accounts($selectedCompanyId, $selectedPlatform, $platformOptions);
        $platformBreakdown = $this->platformBreakdown($accounts, $platformOptions);

        return view('cms.social-media-hub.index', [
            'pageTitle' => 'Social Media Hub',
            'platformOptions' => $platformOptions,
            'companies' => $companies,
            'selectedCompanyId' => $selectedCompanyId,
            'selectedPlatform' => $selectedPlatform,
            'accounts' => $accounts,
            'summary' => [
                'total' => $accounts->count(),
                'active' => $accounts->where('is_active', true)->count(),
                'inactive' => $accounts->where('is_active', false)->count(),
                'companies' => $accounts->pluck('company_id')->unique()->count(),
            ],
            'platformBreakdown' => $platformBreakdown,
            'usedPlatforms' => array_column($platformBreakdown, 'key'),
            'companyBreakdown' => $this->companyBreakdown($accounts),
            'postiz' => $this->postizOverview($accounts, $selectedCompanyId !== null || $selectedPlatform !== null),
            'serviceName' => $this->gateway->name(),
            'requiredSettings' => $this->gateway->requiredSettings(),
            'postStateOptions' => PostizClient::stateOptions(),
            'connectionCompanies' => Company::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'connectionPlatforms' => SocialMediaConnectionRequest::PLATFORMS,
        ]);
    }

    /**
     * Postiz statistics of one linked account over the chosen period.
     */
    public function analytics(Request $request, SocialMediaAccount $socialMediaAccount): View|RedirectResponse
    {
        if (! $socialMediaAccount->isLinkedToPostiz()) {
            return redirect()
                ->route('cms.social-media-hub.index')
                ->with('error', 'This account is not linked to a '.$this->gateway->name().' channel yet.');
        }

        $days = $this->selectedDays($request);
        $metrics = [];
        $postizError = null;

        try {
            $metrics = $this->gateway->analytics((string) $socialMediaAccount->postiz_integration_id, $days);
        } catch (SocialMediaException $exception) {
            $postizError = $exception->getMessage();
        }

        return view('cms.social-media-hub.analytics', [
            'pageTitle' => 'Social Media Analytics',
            'account' => $socialMediaAccount->load(['company:id,name', 'channel.latestStat']),
            'platformOptions' => SocialMediaAccount::platformOptions(),
            'days' => $days,
            'periods' => self::ANALYTICS_PERIODS,
            'metrics' => $metrics,
            'serviceName' => $this->gateway->name(),
            'postizError' => $postizError,
            'hasCharts' => $this->gateway instanceof MetaGateway && $socialMediaAccount->channel !== null,
        ]);
    }

    /**
     * Chart data of one connected account, loaded by the analytics page after the page itself.
     */
    public function charts(Request $request, SocialMediaAccount $socialMediaAccount, MetaAccountCharts $charts): JsonResponse
    {
        abort_unless($this->gateway instanceof MetaGateway && $socialMediaAccount->channel !== null, 404);

        return response()->json($charts->for($socialMediaAccount->channel, $this->selectedDays($request)));
    }

    /**
     * The requested analytics period, or 30 days when none or an unknown one is given.
     */
    private function selectedDays(Request $request): int
    {
        return in_array($request->integer('days'), self::ANALYTICS_PERIODS, true) ? $request->integer('days') : 30;
    }

    /**
     * Postiz connection status and this month's post counts, limited to the listed accounts when the hub is filtered.
     *
     * @param  Collection<int, SocialMediaAccount>  $accounts
     * @return array{configured: bool, error: ?string, channelCount: int, linkedCount: int, totalPosts: int, stateCounts: array<string, int>}
     */
    private function postizOverview(Collection $accounts, bool $isFiltered): array
    {
        $overview = [
            'configured' => $this->gateway->isConfigured(),
            'error' => null,
            'channelCount' => 0,
            'linkedCount' => $accounts->filter(fn (SocialMediaAccount $account): bool => $account->isLinkedToPostiz())->count(),
            'totalPosts' => 0,
            'stateCounts' => array_fill_keys(array_keys(PostizClient::stateOptions()), 0),
        ];

        if (! $overview['configured']) {
            return $overview;
        }

        try {
            $overview['channelCount'] = count($this->gateway->integrations());
            $month = CarbonImmutable::now()->startOfMonth();
            $posts = collect($this->gateway->posts($month, $month->endOfMonth()));
        } catch (SocialMediaException $exception) {
            $overview['error'] = $exception->getMessage();

            return $overview;
        }

        if ($isFiltered) {
            $posts = $posts->whereIn('integration.id', $accounts->pluck('postiz_integration_id')->filter()->all());
        }

        $overview['totalPosts'] = $posts->count();

        foreach ($posts->countBy('state') as $state => $count) {
            if (array_key_exists($state, $overview['stateCounts'])) {
                $overview['stateCounts'][$state] = $count;
            }
        }

        return $overview;
    }

    /**
     * Companies that own at least one social media account, for the company filter.
     *
     * @return EloquentCollection<int, Company>
     */
    private function companiesWithAccounts(): EloquentCollection
    {
        return Company::query()
            ->whereHas('socialMediaAccounts')
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * The requested company, ignored when it owns no social media account.
     *
     * @param  EloquentCollection<int, Company>  $companies
     */
    private function selectedCompanyId(Request $request, EloquentCollection $companies): ?string
    {
        $companyId = $request->string('company')->toString();

        return $companies->contains('id', $companyId) ? $companyId : null;
    }

    /**
     * The requested platform, ignored when it is not a known platform.
     *
     * @param  array<string, array{label: string, icon: string}>  $platformOptions
     */
    private function selectedPlatform(Request $request, array $platformOptions): ?string
    {
        $platform = $request->string('platform')->toString();

        return array_key_exists($platform, $platformOptions) ? $platform : null;
    }

    /**
     * Accounts sorted by company name, then platform in menu order, then account name.
     *
     * @param  array<string, array{label: string, icon: string}>  $platformOptions
     * @return Collection<int, SocialMediaAccount>
     */
    private function accounts(?string $companyId, ?string $platform, array $platformOptions): Collection
    {
        $platformOrder = array_flip(array_keys($platformOptions));
        $sortKey = static fn (SocialMediaAccount $account): array => [
            Str::lower((string) $account->company?->name),
            $platformOrder[$account->platform] ?? PHP_INT_MAX,
            Str::lower($account->account_name),
        ];

        return SocialMediaAccount::query()
            ->with(['company:id,name', 'channel.latestStat'])
            ->when($companyId, fn ($query) => $query->where('company_id', $companyId))
            ->when($platform, fn ($query) => $query->where('platform', $platform))
            ->get()
            ->toBase()
            ->sort(static fn (SocialMediaAccount $first, SocialMediaAccount $second): int => $sortKey($first) <=> $sortKey($second))
            ->values();
    }

    /**
     * Account counts for each platform in use, in menu order, with its share of all listed accounts.
     *
     * @param  Collection<int, SocialMediaAccount>  $accounts
     * @param  array<string, array{label: string, icon: string}>  $platformOptions
     * @return list<array{key: string, label: string, icon: string, total: int, active: int, share: int}>
     */
    private function platformBreakdown(Collection $accounts, array $platformOptions): array
    {
        $accountCount = max($accounts->count(), 1);

        return collect($platformOptions)
            ->map(function (array $option, string $platform) use ($accounts, $accountCount): array {
                $platformAccounts = $accounts->where('platform', $platform);

                return [
                    'key' => $platform,
                    'label' => $option['label'],
                    'icon' => $option['icon'],
                    'total' => $platformAccounts->count(),
                    'active' => $platformAccounts->where('is_active', true)->count(),
                    'share' => (int) round($platformAccounts->count() / $accountCount * 100),
                ];
            })
            ->filter(fn (array $platformRow): bool => $platformRow['total'] > 0)
            ->values()
            ->all();
    }

    /**
     * Account counts for each company, in the same order as the sorted accounts.
     *
     * @param  Collection<int, SocialMediaAccount>  $accounts
     * @return list<array{name: string, total: int, active: int, platforms: array<string, int>}>
     */
    private function companyBreakdown(Collection $accounts): array
    {
        return $accounts
            ->groupBy('company_id')
            ->map(fn (Collection $companyAccounts): array => [
                'name' => (string) $companyAccounts->first()->company?->name,
                'total' => $companyAccounts->count(),
                'active' => $companyAccounts->where('is_active', true)->count(),
                'platforms' => $companyAccounts->countBy('platform')->all(),
            ])
            ->values()
            ->all();
    }
}
