<?php

namespace App\Services\Meta;

use App\Models\SocialMediaPost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends due posts to Facebook and Instagram. The step that makes a post public runs at most once:
 * when its outcome is unknown the post is marked as failed instead of being sent again.
 */
class MetaPostPublisher
{
    private const MAX_ATTEMPTS = 3;

    private const RETRY_MINUTES = 5;

    /**
     * Minutes a post stays reserved for the process that is sending it.
     */
    private const LOCK_MINUTES = 15;

    /**
     * Minutes Instagram may take to prepare the media before the post is given up.
     */
    private const PREPARATION_MINUTES = 60;

    private const STATUS_CHECKS = 8;

    private const STATUS_CHECK_SECONDS = 4;

    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly MetaMediaStore $media,
    ) {}

    /**
     * Send every post whose time has come.
     *
     * @return int Number of posts that were published
     */
    public function publishDue(): int
    {
        return $this->duePosts()
            ->orderBy('publish_at')
            ->pluck('id')
            ->filter(fn (string $postId): bool => $this->publish($postId))
            ->count();
    }

    /**
     * Send one post if it is due and no other process is sending it.
     */
    public function publish(string $postId): bool
    {
        $isClaimed = $this->duePosts()->whereKey($postId)->update(['locked_until' => now()->addMinutes(self::LOCK_MINUTES)]) === 1;

        if (! $isClaimed) {
            return false;
        }

        $post = SocialMediaPost::query()->with('channel')->findOrFail($postId);

        if ($post->publishing_at !== null) {
            $this->fail($post, $this->unknownOutcomeMessage($post));

            return false;
        }

        try {
            $platformPostId = $post->channel->isInstagram() ? $this->sendToInstagram($post) : $this->sendToFacebook($post);
        } catch (MetaException $exception) {
            $this->handleFailure($post, $exception);

            return false;
        } catch (Throwable $exception) {
            report($exception);
            $this->fail($post, $post->publishing_at !== null
                ? $this->unknownOutcomeMessage($post)
                : 'The post could not be sent because of an error on the server.');

            return false;
        }

        if ($platformPostId === null) {
            $post->update(['locked_until' => null]);

            return false;
        }

        $post->update([
            'state' => SocialMediaPost::STATE_PUBLISHED,
            'platform_post_id' => $platformPostId,
            'locked_until' => null,
            'retry_at' => null,
            'error' => null,
        ]);
        $this->finish($post);

        return true;
    }

    /**
     * @return Builder<SocialMediaPost>
     */
    private function duePosts(): Builder
    {
        return SocialMediaPost::query()
            ->where('state', SocialMediaPost::STATE_QUEUE)
            ->where('publish_at', '<=', now())
            ->where(fn (Builder $query) => $query->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('locked_until')->orWhere('locked_until', '<', now()));
    }

    /**
     * Publish text, images or one video on a Facebook Page.
     */
    private function sendToFacebook(SocialMediaPost $post): string
    {
        $channel = $post->channel;
        $video = collect($post->media)->firstWhere('type', SocialMediaPost::MEDIA_VIDEO);

        if ($video !== null) {
            $this->startPublishing($post);

            return $this->id($this->graph->upload(
                "{$channel->external_id}/videos",
                $this->media->absolutePath($video['path']),
                ['description' => $post->content],
                $channel->access_token,
                isVideo: true,
            ));
        }

        $attachments = [];

        foreach ($post->media as $index => $image) {
            $photo = $this->graph->upload(
                "{$channel->external_id}/photos",
                $this->media->absolutePath($image['path']),
                ['published' => 'false'],
                $channel->access_token,
            );
            $attachments["attached_media[{$index}]"] = json_encode(['media_fbid' => $this->id($photo)], JSON_THROW_ON_ERROR);
        }

        $this->startPublishing($post);

        return $this->id($this->graph->post("{$channel->external_id}/feed", ['message' => $post->content, ...$attachments], $channel->access_token));
    }

    /**
     * Prepare the media on Instagram and publish it once it is ready.
     *
     * @return string|null Null while Instagram is still preparing the media
     */
    private function sendToInstagram(SocialMediaPost $post): ?string
    {
        $channel = $post->channel;

        if (! $this->media->isPubliclyReachable()) {
            throw self::mediaNotReachable();
        }

        if ($post->container_id === null) {
            $post->update(['container_id' => $this->createContainer($post), 'container_created_at' => now()]);
        }

        if (! $this->isContainerReady($post)) {
            return null;
        }

        $this->startPublishing($post);

        return $this->id($this->graph->post("{$channel->external_id}/media_publish", ['creation_id' => $post->container_id], $channel->access_token));
    }

    public static function mediaNotReachable(): MetaException
    {
        return new MetaException('Instagram downloads images and videos from this server, so META_MEDIA_URL in the .env file must be its public https address.');
    }

    private function createContainer(SocialMediaPost $post): string
    {
        $channel = $post->channel;
        $path = "{$channel->external_id}/media";
        $caption = ['caption' => $post->content];
        $files = array_values($post->media);

        if ($files[0]['type'] === SocialMediaPost::MEDIA_VIDEO) {
            return $this->id($this->graph->post($path, [
                'media_type' => 'REELS',
                'video_url' => $this->media->publicUrl($post, 0),
                'share_to_feed' => 'true',
                ...$caption,
            ], $channel->access_token));
        }

        if (count($files) === 1) {
            return $this->id($this->graph->post($path, ['image_url' => $this->media->publicUrl($post, 0), ...$caption], $channel->access_token));
        }

        $children = array_map(fn (int $index): string => $this->id($this->graph->post($path, [
            'image_url' => $this->media->publicUrl($post, $index),
            'is_carousel_item' => 'true',
        ], $channel->access_token)), array_keys($files));

        return $this->id($this->graph->post($path, ['media_type' => 'CAROUSEL', 'children' => implode(',', $children), ...$caption], $channel->access_token));
    }

    /**
     * Wait briefly for Instagram to prepare the media. Videos that need longer are checked again on the next run.
     */
    private function isContainerReady(SocialMediaPost $post): bool
    {
        for ($check = 1; $check <= self::STATUS_CHECKS; $check++) {
            $status = $this->graph->get((string) $post->container_id, ['fields' => 'status_code,status'], $post->channel->access_token);

            if (($status['status_code'] ?? null) === 'FINISHED') {
                return true;
            }

            if (($status['status_code'] ?? null) !== 'IN_PROGRESS') {
                $post->update(['container_id' => null]);
                $reason = is_string($status['status'] ?? null) ? ' '.Str::limit($status['status'], 300) : '';

                throw new MetaException('Instagram could not process the media.'.$reason);
            }

            if ($check < self::STATUS_CHECKS) {
                Sleep::for(self::STATUS_CHECK_SECONDS)->seconds();
            }
        }

        if ($post->container_created_at?->lte(now()->subMinutes(self::PREPARATION_MINUTES))) {
            $post->update(['container_id' => null]);

            throw new MetaException('Instagram took too long to process the media.');
        }

        return false;
    }

    /**
     * Record that the post is about to become public, before asking Meta to do so.
     */
    private function startPublishing(SocialMediaPost $post): void
    {
        $post->update(['publishing_at' => now()]);
    }

    private function handleFailure(SocialMediaPost $post, MetaException $exception): void
    {
        if ($exception->isTokenInvalid) {
            $post->channel->update(['needs_reconnect' => true]);
        }

        if ($post->publishing_at !== null && $exception->isOutcomeUnknown) {
            $this->fail($post, $this->unknownOutcomeMessage($post));

            return;
        }

        $attempts = $post->attempts + 1;

        if ($exception->isTemporary && $attempts < self::MAX_ATTEMPTS) {
            $post->update([
                'attempts' => $attempts,
                'retry_at' => now()->addMinutes(self::RETRY_MINUTES),
                'locked_until' => null,
                'publishing_at' => null,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $this->fail($post, $exception->getMessage());
    }

    private function fail(SocialMediaPost $post, string $message): void
    {
        $post->update(['state' => SocialMediaPost::STATE_ERROR, 'error' => $message, 'locked_until' => null, 'retry_at' => null]);
    }

    private function unknownOutcomeMessage(SocialMediaPost $post): string
    {
        $platform = $post->channel->isInstagram() ? 'Instagram' : 'Facebook';

        return "Meta did not confirm whether this post was published. Check the {$platform} account before sending it again.";
    }

    /**
     * Look up the public link and free the storage. The post is already public, so problems here do not make it fail.
     */
    private function finish(SocialMediaPost $post): void
    {
        try {
            $post->update(['permalink' => $this->permalink($post)]);
        } catch (MetaException) {
            // The post list simply shows no link.
        }

        $this->media->deleteUnused(array_column($post->media, 'path'));
    }

    private function permalink(SocialMediaPost $post): ?string
    {
        $field = $post->channel->isInstagram() ? 'permalink' : 'permalink_url';
        $link = $this->graph->get((string) $post->platform_post_id, ['fields' => $field], $post->channel->access_token)[$field] ?? null;

        if (! is_string($link) || $link === '') {
            return null;
        }

        return Str::startsWith($link, '/') ? 'https://www.facebook.com'.$link : $link;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function id(array $response): string
    {
        $id = $response['id'] ?? null;

        if (! is_string($id) && ! is_int($id)) {
            throw MetaException::unexpectedResponse();
        }

        return (string) $id;
    }
}
