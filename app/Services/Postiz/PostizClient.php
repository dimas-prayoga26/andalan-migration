<?php

namespace App\Services\Postiz;

use App\Services\SocialMedia\SocialMediaGateway;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Client for the public API of the self-hosted Postiz instance: channels, posts, media uploads and analytics.
 */
class PostizClient implements SocialMediaGateway
{
    public const STATE_QUEUE = 'QUEUE';

    public const STATE_PUBLISHED = 'PUBLISHED';

    public const STATE_ERROR = 'ERROR';

    public const STATE_DRAFT = 'DRAFT';

    /**
     * Postiz requires a period even though a post's figures always cover its whole lifetime.
     */
    private const POST_ANALYTICS_DAYS = 30;

    /**
     * Post states keyed by the value Postiz reports, with the label and badge class shown in the CMS.
     *
     * @return array<string, array{label: string, badge: string}>
     */
    public static function stateOptions(): array
    {
        return [
            self::STATE_QUEUE => ['label' => 'Scheduled', 'badge' => 'badge-warning'],
            self::STATE_PUBLISHED => ['label' => 'Published', 'badge' => 'badge-success'],
            self::STATE_ERROR => ['label' => 'Failed', 'badge' => 'badge-danger'],
            self::STATE_DRAFT => ['label' => 'Draft', 'badge' => 'badge-secondary'],
        ];
    }

    public function name(): string
    {
        return 'Postiz';
    }

    public function requiredSettings(): array
    {
        return ['POSTIZ_API_URL', 'POSTIZ_API_KEY'];
    }

    public function publish(string $type, CarbonInterface $publishAt, string $content, array $channels, array $media): void
    {
        $this->createPost(PostizPostPayload::make($type, $publishAt, $content, $channels, $media));
    }

    public function isConfigured(): bool
    {
        return filled(config('services.postiz.url')) && filled(config('services.postiz.key'));
    }

    /**
     * Postiz expects UTC ISO 8601 dates with milliseconds, such as 2026-12-18T03:00:00.000Z.
     */
    public static function formatDate(CarbonInterface $date): string
    {
        return $date->copy()->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * Channels connected in Postiz.
     *
     * @return list<array{id: string, name: string, identifier: string, picture: ?string, profile: ?string, disabled: bool}>
     */
    public function integrations(): array
    {
        $integrations = $this->send(fn (PendingRequest $request): Response => $request->get('integrations'))->json();

        if (! is_array($integrations)) {
            throw PostizException::unexpectedResponse();
        }

        return collect($integrations)
            ->filter(fn (mixed $integration): bool => is_array($integration) && $this->stringValue($integration, 'id') !== null)
            ->map(fn (array $integration): array => [
                'id' => (string) $this->stringValue($integration, 'id'),
                'name' => $this->stringValue($integration, 'name') ?? (string) $this->stringValue($integration, 'id'),
                'identifier' => $this->stringValue($integration, 'identifier') ?? $this->stringValue($integration, 'providerIdentifier') ?? '',
                'picture' => $this->httpUrl($integration['picture'] ?? null),
                'profile' => $this->stringValue($integration, 'profile'),
                'disabled' => (bool) ($integration['disabled'] ?? false),
            ])
            ->values()
            ->all();
    }

    /**
     * A one-hour Postiz link that takes the browser to the platform's sign-in and, once one account is connected, back to the return URL.
     * Postiz adds "added" (the channel type) to the return URL on success and "msg" on failure; a cancelled connection adds neither.
     */
    public function connectLink(string $integration, string $returnUrl): string
    {
        $link = $this->httpUrl($this->send(fn (PendingRequest $request): Response => $request->post('integrations/connect', [
            'integration' => $integration,
            'redirectUrl' => $returnUrl,
            'allowMultiple' => false,
        ]))->json('url'));

        if ($link === null) {
            throw PostizException::unexpectedResponse();
        }

        return $link;
    }

    /**
     * Posts whose publish date falls between the two dates.
     *
     * @return list<array{id: string, content: string, publishDate: ?string, state: string, releaseUrl: ?string, error: ?string, integration: array{id: ?string, name: ?string, identifier: ?string, picture: ?string}}>
     */
    public function posts(CarbonInterface $start, CarbonInterface $end): array
    {
        $posts = $this->send(fn (PendingRequest $request): Response => $request->get('posts', [
            'startDate' => self::formatDate($start),
            'endDate' => self::formatDate($end),
        ]))->json('posts');

        if (! is_array($posts)) {
            throw PostizException::unexpectedResponse();
        }

        return collect($posts)
            ->filter(fn (mixed $post): bool => is_array($post) && $this->stringValue($post, 'id') !== null)
            ->map(function (array $post): array {
                $integration = is_array($post['integration'] ?? null) ? $post['integration'] : [];

                return [
                    'id' => (string) $this->stringValue($post, 'id'),
                    'content' => $this->stringValue($post, 'content') ?? '',
                    'publishDate' => $this->stringValue($post, 'publishDate'),
                    'state' => Str::upper($this->stringValue($post, 'state') ?? ''),
                    'releaseUrl' => $this->httpUrl($post['releaseURL'] ?? null),
                    'error' => $this->stringValue($post, 'error'),
                    'integration' => [
                        'id' => $this->stringValue($integration, 'id'),
                        'name' => $this->stringValue($integration, 'name'),
                        'identifier' => $this->stringValue($integration, 'providerIdentifier') ?? $this->stringValue($integration, 'identifier'),
                        'picture' => $this->httpUrl($integration['picture'] ?? null),
                    ],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Create posts from a body built by PostizPostPayload.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string> IDs of the created posts
     */
    public function createPost(array $payload): array
    {
        $createdPosts = $this->send(fn (PendingRequest $request): Response => $request->post('posts', $payload))->json();

        return collect(is_array($createdPosts) ? $createdPosts : [])
            ->map(fn (mixed $createdPost): ?string => is_array($createdPost) ? $this->stringValue($createdPost, 'postId') : null)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Delete a post together with the other posts Postiz created in the same group.
     */
    public function deletePost(string $postId): void
    {
        $this->send(fn (PendingRequest $request): Response => $request->delete('posts/'.rawurlencode($postId)));
    }

    /**
     * Disconnect a channel. Postiz also removes every post it holds for the channel, so scheduled ones are not published;
     * posts already on the platform stay there.
     */
    public function deleteIntegration(string $integrationId): void
    {
        $this->send(fn (PendingRequest $request): Response => $request->delete('integrations/'.rawurlencode($integrationId)));
    }

    /**
     * Upload an image or video to the Postiz media library so it can be attached to a post.
     *
     * @return array{id: string, path: string}
     */
    public function upload(UploadedFile $file): array
    {
        $media = $this->send(fn (PendingRequest $request): Response => $request
            ->attach('file', $file->getContent(), $file->getClientOriginalName())
            ->post('upload'))
            ->json();

        $mediaId = is_array($media) ? $this->stringValue($media, 'id') : null;
        $mediaPath = is_array($media) ? $this->stringValue($media, 'path') : null;

        if ($mediaId === null || $mediaPath === null) {
            throw PostizException::unexpectedResponse();
        }

        return ['id' => $mediaId, 'path' => $mediaPath];
    }

    /**
     * Channel statistics for the last given number of days, one entry per metric Postiz reports for the platform.
     *
     * @return list<array{label: string, value: int|float|null}>
     */
    public function analytics(string $integrationId, int $days): array
    {
        return $this->metrics('analytics/'.rawurlencode($integrationId), $days);
    }

    /**
     * Statistics of one published post since it was published, empty while the platform has none. Postiz keeps them for an hour.
     *
     * @return list<array{label: string, value: int|float|null}>
     */
    public function postAnalytics(string $postId): array
    {
        return $this->metrics('analytics/post/'.rawurlencode($postId), self::POST_ANALYTICS_DAYS);
    }

    /**
     * A statistics figure as shown in the CMS, such as 1.200 or 2,50.
     */
    public static function formatMetric(int|float|null $value): string
    {
        if ($value === null) {
            return '-';
        }

        return number_format($value, floor($value) == $value ? 0 : 2, ',', '.');
    }

    /**
     * The percentage change Postiz sends along is a fixed placeholder, not a measurement, so it is left out.
     * Facebook reports some metrics twice; the highest figure is kept.
     *
     * @return list<array{label: string, value: int|float|null}>
     */
    private function metrics(string $path, int $days): array
    {
        $metrics = $this->send(fn (PendingRequest $request): Response => $request->get($path, ['date' => $days]))->json();

        if (! is_array($metrics)) {
            throw PostizException::unexpectedResponse();
        }

        return collect($metrics)
            ->filter(fn (mixed $metric): bool => is_array($metric) && $this->stringValue($metric, 'label') !== null)
            ->groupBy(fn (array $metric): string => (string) $this->stringValue($metric, 'label'))
            ->map(fn (Collection $sameMetrics, string $label): array => [
                'label' => $label,
                'value' => $sameMetrics->map(fn (array $metric): int|float|null => $this->metricValue($metric))->max(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        if (! $this->isConfigured()) {
            throw PostizException::notConfigured();
        }

        try {
            $response = $call($this->request());
        } catch (ConnectionException) {
            throw PostizException::unreachable();
        }

        if ($response->failed()) {
            throw PostizException::rejected($response->status(), $this->errorReason($response));
        }

        return $response;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.postiz.url'), '/'))
            ->withHeaders(['Authorization' => (string) config('services.postiz.key')])
            ->acceptJson()
            ->timeout(max(1, (int) config('services.postiz.timeout', 15)));
    }

    private function errorReason(Response $response): ?string
    {
        $message = $response->json('message');

        if (is_array($message)) {
            $message = implode(' ', array_filter($message, 'is_string'));
        }

        return is_string($message) && trim($message) !== '' ? Str::limit(trim($message), 300) : null;
    }

    /**
     * A metric's figure: the value Postiz totals itself, otherwise the daily values averaged or summed as Postiz flags it.
     *
     * @param  array<string, mixed>  $metric
     */
    private function metricValue(array $metric): int|float|null
    {
        if (is_numeric($metric['total'] ?? null)) {
            return $metric['total'] + 0;
        }

        $dailyValues = collect(is_array($metric['data'] ?? null) ? $metric['data'] : [])
            ->map(fn (mixed $point): mixed => is_array($point) ? ($point['total'] ?? null) : null)
            ->filter(fn (mixed $value): bool => is_numeric($value))
            ->map(fn (mixed $value): int|float => $value + 0);

        if ($dailyValues->isEmpty()) {
            return null;
        }

        return ($metric['average'] ?? false) === true
            ? round($dailyValues->avg(), 2)
            : $dailyValues->sum();
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private function stringValue(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;

        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function httpUrl(mixed $url): ?string
    {
        return is_string($url) && Str::startsWith(Str::lower($url), ['http://', 'https://']) ? $url : null;
    }
}
