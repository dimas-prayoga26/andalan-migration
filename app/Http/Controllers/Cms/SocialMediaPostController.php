<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Http\Requests\Cms\SocialMediaPostRequest;
use App\Http\Requests\Cms\SocialMediaPostUpdateRequest;
use App\Models\SocialMediaAccount;
use App\Models\SocialMediaPost;
use App\Services\Claude\ClaudeAssistant;
use App\Services\Meta\MetaGateway;
use App\Services\Meta\MetaPostHistory;
use App\Services\Postiz\PostizClient;
use App\Services\Postiz\PostizPostPayload;
use App\Services\SocialMedia\SocialMediaException;
use App\Services\SocialMedia\SocialMediaGateway;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Posts published, scheduled or drafted for the accounts linked in the CMS.
 */
class SocialMediaPostController extends Controller
{
    /**
     * Postiz providers whose posts cannot be text only.
     */
    private const MEDIA_REQUIRED_PROVIDERS = ['instagram', 'tiktok', 'youtube'];

    /**
     * Metrics worth showing in the post list, most important first, with their icon.
     */
    private const HEADLINE_METRICS = [
        'Views' => 'fa-solid fa-eye',
        'Impressions' => 'fa-solid fa-eye',
        'Likes' => 'fa-solid fa-heart',
        'Reactions' => 'fa-solid fa-heart',
        'Comments' => 'fa-solid fa-comment',
        'Replies' => 'fa-solid fa-comment',
        'Clicks' => 'fa-solid fa-arrow-pointer',
        'Shares' => 'fa-solid fa-share',
    ];

    private const HEADLINE_METRIC_COUNT = 3;

    public function __construct(private readonly SocialMediaGateway $gateway) {}

    public function index(Request $request, MetaPostHistory $history): View
    {
        $month = $this->selectedMonth($request);
        $stateOptions = PostizClient::stateOptions();
        $selectedState = array_key_exists($request->string('state')->toString(), $stateOptions) ? $request->string('state')->toString() : null;
        $linkedAccounts = $this->linkedAccounts();
        $selectedAccount = $linkedAccounts->firstWhere('id', $request->string('account')->toString());
        $postizError = null;
        $posts = collect();
        $historyErrors = [];

        if ($this->gateway->isConfigured()) {
            try {
                $posts = $this->postRows($this->gateway->posts($month, $month->endOfMonth()), $linkedAccounts);
            } catch (SocialMediaException $exception) {
                $postizError = $exception->getMessage();
            }
        }

        if ($this->gateway instanceof MetaGateway && $this->gateway->isConfigured() && $month->isPast()) {
            $historyAccounts = $selectedAccount instanceof SocialMediaAccount ? $linkedAccounts->only([$selectedAccount->id]) : $linkedAccounts;
            [$platformPosts, $historyErrors] = $this->platformPosts($history, $historyAccounts->load('channel'), $month);
            $posts = $posts->concat($platformPosts)->sortByDesc(fn (array $post): int => $post['publishedAt']?->getTimestamp() ?? 0)->values();
        }

        if ($selectedAccount instanceof SocialMediaAccount) {
            $posts = $posts->filter(fn (array $post): bool => $post['channelId'] === $selectedAccount->postiz_integration_id)->values();
        }

        $stateCounts = $posts->countBy('state');

        return view('cms.social-media-posts.index', [
            'pageTitle' => 'Social Media Posts',
            'serviceName' => $this->gateway->name(),
            'requiredSettings' => $this->gateway->requiredSettings(),
            'canEditPosts' => $this->gateway instanceof MetaGateway,
            'postizConfigured' => $this->gateway->isConfigured(),
            'postizError' => $postizError,
            'historyErrors' => $historyErrors,
            'month' => $month,
            'stateOptions' => $stateOptions,
            'selectedState' => $selectedState,
            'linkedAccounts' => $linkedAccounts,
            'selectedAccountId' => $selectedAccount?->id,
            'stateCounts' => collect($stateOptions)->map(fn (array $option, string $state): int => (int) $stateCounts->get($state, 0))->all(),
            'totalPosts' => $posts->count(),
            'posts' => $selectedState === null ? $posts : $posts->where('state', $selectedState)->values(),
            'platformOptions' => SocialMediaAccount::platformOptions(),
            'metricIcons' => self::HEADLINE_METRICS,
        ]);
    }

    public function create(ClaudeAssistant $claude): View|RedirectResponse
    {
        if (! $this->gateway->isConfigured()) {
            return redirect()->route('cms.social-media-posts.index')->with('error', $this->gateway->name().' is not configured yet. Fill in '.implode(' and ', $this->gateway->requiredSettings()).' in the .env file.');
        }

        try {
            $channels = collect($this->gateway->integrations())->keyBy('id');
        } catch (SocialMediaException $exception) {
            return redirect()->route('cms.social-media-posts.index')->with('error', $exception->getMessage());
        }

        $accountOptions = $this->linkedAccounts(activeOnly: true)
            ->sortBy(fn (SocialMediaAccount $account): string => Str::lower($account->company?->name.'|'.$account->account_name))
            ->map(function (SocialMediaAccount $account) use ($channels): array {
                $channel = $channels->get($account->postiz_integration_id);

                return [
                    'account' => $account,
                    'channel' => $channel,
                    'isAvailable' => is_array($channel) && ! $channel['disabled'],
                ];
            })
            ->values();

        return view('cms.social-media-posts.create', [
            'pageTitle' => 'Create Post',
            'serviceName' => $this->gateway->name(),
            'accountOptions' => $accountOptions,
            'platformOptions' => SocialMediaAccount::platformOptions(),
            'defaultScheduleAt' => CarbonImmutable::now()->addHour()->startOfHour(),
            'maxMediaFiles' => SocialMediaPostRequest::MAX_MEDIA_FILES,
            'isAiConfigured' => $claude->isConfigured(),
        ]);
    }

    public function store(SocialMediaPostRequest $request): RedirectResponse
    {
        $accounts = SocialMediaAccount::query()->whereIn('id', $request->validated('account_ids'))->get();
        $uploadedMedia = $request->file('media', []);
        $mediaFiles = array_values(array_filter(
            is_array($uploadedMedia) ? $uploadedMedia : [$uploadedMedia],
            fn (mixed $file): bool => $file instanceof UploadedFile,
        ));
        $type = (string) $request->validated('type');
        $scheduledAt = $request->validated('scheduled_at');
        $publishAt = $type !== PostizPostPayload::TYPE_NOW && filled($scheduledAt)
            ? CarbonImmutable::parse($scheduledAt)
            : CarbonImmutable::now();

        try {
            $channels = $this->channelsFor($accounts);
            $this->ensureMediaFitsChannels($channels, $mediaFiles);
            $media = array_map(fn (UploadedFile $file): array => $this->gateway->upload($file), $mediaFiles);
            $this->gateway->publish($type, $publishAt, (string) $request->validated('content'), $channels, $media);
        } catch (SocialMediaException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        $accountCount = $accounts->count().' '.Str::plural('account', $accounts->count());
        $message = match ($type) {
            PostizPostPayload::TYPE_SCHEDULE => "The post is scheduled for {$publishAt->format('d M Y H:i')} on {$accountCount}.",
            PostizPostPayload::TYPE_DRAFT => "The post is saved as a draft for {$accountCount}.",
            default => "The post has been sent to {$accountCount} for publishing.",
        };

        return redirect()
            ->route('cms.social-media-posts.index', ['month' => $publishAt->format('Y-m')])
            ->with('status', $message);
    }

    /**
     * Statistics of one published post, loaded by the post list after the page itself.
     */
    public function insights(string $postId): JsonResponse
    {
        try {
            $metrics = collect($this->gateway->postAnalytics($postId))
                ->map(fn (array $metric): array => ['label' => $metric['label'], 'value' => PostizClient::formatMetric($metric['value'])]);
        } catch (SocialMediaException $exception) {
            return response()->json(['message' => $exception->getMessage()], 502);
        }

        $metricsByLabel = $metrics->keyBy('label');

        return response()->json([
            'metrics' => $metrics->all(),
            'headline' => collect(self::HEADLINE_METRICS)
                ->filter(fn (string $icon, string $label): bool => $metricsByLabel->has($label))
                ->take(self::HEADLINE_METRIC_COUNT)
                ->map(fn (string $icon, string $label): array => [...$metricsByLabel->get($label), 'icon' => $icon])
                ->values()
                ->all(),
        ]);
    }

    /**
     * Change the caption or schedule of a post that is not published yet. Only posts the CMS sends itself can be changed here.
     */
    public function update(SocialMediaPostUpdateRequest $request, string $postId): RedirectResponse
    {
        abort_unless($this->gateway instanceof MetaGateway, 404);

        $type = (string) $request->validated('type');
        $scheduledAt = $request->validated('scheduled_at');
        $publishAt = $type !== PostizPostPayload::TYPE_NOW && filled($scheduledAt)
            ? CarbonImmutable::parse($scheduledAt)
            : CarbonImmutable::now();

        try {
            $this->gateway->updatePost($postId, $type, $publishAt, (string) $request->validated('content'));
        } catch (SocialMediaException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('cms.social-media-posts.index', ['month' => $publishAt->format('Y-m')])
            ->with('status', match ($type) {
                PostizPostPayload::TYPE_SCHEDULE => "The post is scheduled for {$publishAt->format('d M Y H:i')}.",
                PostizPostPayload::TYPE_DRAFT => 'The draft has been saved.',
                default => 'The post has been sent for publishing.',
            });
    }

    public function destroy(Request $request, string $postId): JsonResponse|RedirectResponse
    {
        $redirect = redirect()->route('cms.social-media-posts.index', array_filter(['month' => $request->string('month')->toString()]));

        try {
            $this->gateway->deletePost($postId);
        } catch (SocialMediaException $exception) {
            return $this->tableActionResponse($request, $redirect, $exception->getMessage(), false);
        }

        return $this->tableActionResponse($request, $redirect, $this->gateway instanceof MetaGateway ? 'The post has been deleted.' : 'The post has been deleted from '.$this->gateway->name().'.');
    }

    /**
     * The requested month, or the current month when none or an invalid one is given.
     */
    private function selectedMonth(Request $request): CarbonImmutable
    {
        $month = $request->string('month')->toString();

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1) {
            return CarbonImmutable::createFromFormat('!Y-m', $month, config('app.timezone'));
        }

        return CarbonImmutable::now()->startOfMonth();
    }

    /**
     * Accounts linked to a Postiz channel.
     *
     * @return EloquentCollection<int, SocialMediaAccount>
     */
    private function linkedAccounts(bool $activeOnly = false): EloquentCollection
    {
        return SocialMediaAccount::query()
            ->with('company:id,name')
            ->whereNotNull('postiz_integration_id')
            ->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->orderBy('account_name')
            ->get();
    }

    /**
     * Postiz posts matched to their CMS account, newest first.
     *
     * @param  list<array{id: string, content: string, publishDate: ?string, state: string, releaseUrl: ?string, error: ?string, integration: array{id: ?string, name: ?string, identifier: ?string, picture: ?string}}>  $posts
     * @param  EloquentCollection<int, SocialMediaAccount>  $linkedAccounts
     * @return Collection<int, array{id: string, channelId: ?string, channelName: string, channelIdentifier: ?string, account: ?SocialMediaAccount, publishedAt: ?CarbonImmutable, content: string, excerpt: string, state: string, releaseUrl: ?string, error: ?string, platformFigures: ?array<string, int>}>
     */
    private function postRows(array $posts, EloquentCollection $linkedAccounts): Collection
    {
        $accountsByChannel = $linkedAccounts->keyBy('postiz_integration_id');

        return collect($posts)
            ->map(fn (array $post): array => [
                'id' => $post['id'],
                'channelId' => $post['integration']['id'],
                'channelName' => $post['integration']['name'] ?? 'Unknown channel',
                'channelIdentifier' => $post['integration']['identifier'],
                'account' => $accountsByChannel->get($post['integration']['id']),
                'publishedAt' => $this->localDate($post['publishDate']),
                'content' => $post['content'],
                'excerpt' => $this->excerpt($post['content']),
                'state' => $post['state'],
                'releaseUrl' => $post['releaseUrl'],
                'error' => $post['error'],
                'platformFigures' => null,
            ])
            ->sortByDesc(fn (array $post): int => $post['publishedAt']?->getTimestamp() ?? 0)
            ->values();
    }

    /**
     * Posts of the month that were made on Facebook or Instagram itself, without those the CMS already lists.
     *
     * @param  EloquentCollection<int, SocialMediaAccount>  $accounts
     * @return array{Collection<int, array<string, mixed>>, list<string>}
     */
    private function platformPosts(MetaPostHistory $history, EloquentCollection $accounts, CarbonImmutable $month): array
    {
        $rows = collect();
        $errors = [];

        foreach ($accounts as $account) {
            if ($account->channel === null) {
                continue;
            }

            try {
                $platformPosts = $history->between($account->channel, $month, $month->endOfMonth());
            } catch (SocialMediaException $exception) {
                $errors[] = "Older posts of {$account->account_name} could not be loaded. {$exception->getMessage()}";

                continue;
            }

            $knownPosts = SocialMediaPost::query()
                ->where('channel_id', $account->channel->id)
                ->whereIn('platform_post_id', collect($platformPosts)->pluck('ids')->flatten())
                ->pluck('platform_post_id')
                ->all();

            foreach ($platformPosts as $post) {
                if (array_intersect($post['ids'], $knownPosts) !== []) {
                    continue;
                }

                $rows->push([
                    'id' => null,
                    'channelId' => $account->channel->id,
                    'channelName' => $account->channel->name,
                    'channelIdentifier' => $account->channel->platform,
                    'account' => $account,
                    'publishedAt' => $this->localDate($post['publishedAt']),
                    'content' => $post['content'],
                    'excerpt' => $this->excerpt($post['content']),
                    'state' => PostizClient::STATE_PUBLISHED,
                    'releaseUrl' => $post['permalink'],
                    'error' => null,
                    'platformFigures' => array_filter(['Likes' => $post['likes'], 'Comments' => $post['comments']], is_int(...)),
                ]);
            }
        }

        return [$rows, $errors];
    }

    /**
     * Postiz channels for the chosen accounts; every account must still have an enabled channel in Postiz.
     *
     * @param  EloquentCollection<int, SocialMediaAccount>  $accounts
     * @return list<array{id: string, identifier: string}>
     */
    private function channelsFor(EloquentCollection $accounts): array
    {
        $channels = collect($this->gateway->integrations())->keyBy('id');
        $unavailableAccounts = $accounts->filter(
            fn (SocialMediaAccount $account): bool => $channels->get($account->postiz_integration_id)['disabled'] ?? true,
        );

        if ($unavailableAccounts->isNotEmpty()) {
            throw ValidationException::withMessages([
                'account_ids' => 'These accounts have no active channel in '.$this->gateway->name().': '.$unavailableAccounts->pluck('account_name')->implode(', ').'.',
            ]);
        }

        return $accounts
            ->map(fn (SocialMediaAccount $account): array => [
                'id' => (string) $account->postiz_integration_id,
                'identifier' => (string) $channels->get($account->postiz_integration_id)['identifier'],
            ])
            ->values()
            ->all();
    }

    /**
     * Instagram, TikTok and YouTube cannot publish text alone, and YouTube needs a video.
     *
     * @param  list<array{id: string, identifier: string}>  $channels
     * @param  list<UploadedFile>  $mediaFiles
     */
    private function ensureMediaFitsChannels(array $channels, array $mediaFiles): void
    {
        $identifiers = collect($channels)->pluck('identifier');

        if ($mediaFiles === [] && $identifiers->contains(fn (string $identifier): bool => Str::startsWith($identifier, self::MEDIA_REQUIRED_PROVIDERS))) {
            throw ValidationException::withMessages(['media' => 'Instagram, TikTok and YouTube posts need at least one image or video.']);
        }

        $hasVideo = collect($mediaFiles)->contains(fn (UploadedFile $file): bool => Str::startsWith((string) $file->getMimeType(), 'video/'));

        if (! $hasVideo && $identifiers->contains(fn (string $identifier): bool => Str::startsWith($identifier, 'youtube'))) {
            throw ValidationException::withMessages(['media' => 'YouTube posts need an MP4 video.']);
        }
    }

    private function localDate(?string $date): ?CarbonImmutable
    {
        if ($date === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($date)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Plain-text preview of a caption that Postiz may store as HTML.
     */
    private function excerpt(string $content): string
    {
        $text = preg_replace('/<br\s*\/?>|<\/(p|div|li|h[1-6])>/i', ' ', $content) ?? $content;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return Str::limit(trim((string) preg_replace('/\s+/u', ' ', $text)), 160);
    }
}
