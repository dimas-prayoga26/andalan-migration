<?php

namespace App\Services\SocialMedia;

use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;

/**
 * Where the CMS posts through: Meta directly, or a Postiz server. SOCIAL_MEDIA_DRIVER chooses which one is used.
 */
interface SocialMediaGateway
{
    /**
     * Name of the service as shown in the CMS.
     */
    public function name(): string;

    /**
     * The .env keys the service needs, for the message shown while it is not configured.
     *
     * @return list<string>
     */
    public function requiredSettings(): array;

    public function isConfigured(): bool;

    /**
     * Connected channels.
     *
     * @return list<array{id: string, name: string, identifier: string, picture: ?string, profile: ?string, disabled: bool}>
     */
    public function integrations(): array;

    /**
     * Disconnect a channel together with the posts held for it.
     */
    public function deleteIntegration(string $integrationId): void;

    /**
     * Posts whose publish date falls between the two dates.
     *
     * @return list<array{id: string, content: string, publishDate: ?string, state: string, releaseUrl: ?string, error: ?string, integration: array{id: ?string, name: ?string, identifier: ?string, picture: ?string}}>
     */
    public function posts(CarbonInterface $start, CarbonInterface $end): array;

    /**
     * Store an image or video so it can be attached to a post.
     *
     * @return array{id: string, path: string}
     */
    public function upload(UploadedFile $file): array;

    /**
     * Publish, schedule or draft one post for every given channel.
     *
     * @param  list<array{id: string, identifier: string}>  $channels
     * @param  list<array{id: string, path: string}>  $media
     */
    public function publish(string $type, CarbonInterface $publishAt, string $content, array $channels, array $media): void;

    public function deletePost(string $postId): void;

    /**
     * Channel statistics for the last given number of days.
     *
     * @return list<array{label: string, value: int|float|null}>
     */
    public function analytics(string $integrationId, int $days): array;

    /**
     * Statistics of one published post since it was published.
     *
     * @return list<array{label: string, value: int|float|null}>
     */
    public function postAnalytics(string $postId): array;
}
