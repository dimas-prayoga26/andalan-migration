<?php

namespace App\Services\Meta;

use App\Models\SocialMediaPost;
use GdImage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Keeps the media of unpublished posts outside the public folder and hands Meta a short-lived signed link to it.
 */
class MetaMediaStore
{
    private const DISK = 'local';

    private const DIRECTORY = 'social-media';

    /**
     * Instagram shows at most 1440 pixels across; anything larger only costs storage.
     */
    private const MAX_IMAGE_SIDE = 2048;

    private const MAX_IMAGE_PIXELS = 50_000_000;

    private const JPEG_QUALITY = 90;

    private const LINK_MINUTES = 120;

    /**
     * Hours an uploaded file may exist without belonging to an unpublished post.
     */
    private const UNUSED_HOURS = 24;

    /**
     * Images become JPEG, the only format Instagram accepts. Videos are stored as they are.
     */
    public function store(UploadedFile $file): string
    {
        $isVideo = $file->getMimeType() === 'video/mp4';
        $path = self::DIRECTORY.'/'.Str::uuid().($isVideo ? '.mp4' : '.jpg');

        if ($isVideo) {
            $isStored = $this->disk()->putFileAs(self::DIRECTORY, $file, basename($path)) !== false;
        } else {
            $isStored = $this->disk()->put($path, $this->jpeg($file));
        }

        if (! $isStored) {
            throw new MetaException('The media file could not be saved on the server.');
        }

        return $path;
    }

    /**
     * Details of a stored file. Only files this class stored itself are accepted.
     *
     * @return array{path: string, type: string, ratio: ?float}
     */
    public function describe(string $path): array
    {
        if (preg_match('#^'.self::DIRECTORY.'/[0-9a-f-]{36}\.(jpg|mp4)$#', $path) !== 1 || ! $this->disk()->exists($path)) {
            throw new MetaException('A media file of this post is missing on the server.');
        }

        if (Str::endsWith($path, '.mp4')) {
            return ['path' => $path, 'type' => SocialMediaPost::MEDIA_VIDEO, 'ratio' => null];
        }

        $size = @getimagesize($this->absolutePath($path));

        return [
            'path' => $path,
            'type' => SocialMediaPost::MEDIA_IMAGE,
            'ratio' => is_array($size) && $size[1] > 0 ? round($size[0] / $size[1], 4) : null,
        ];
    }

    public function absolutePath(string $path): string
    {
        return $this->disk()->path($path);
    }

    /**
     * Whether Meta can download media from this server: a public https address, not a local one.
     */
    public function isPubliclyReachable(): bool
    {
        $url = parse_url((string) config('services.meta.media_url'));
        $host = Str::lower((string) ($url['host'] ?? ''));

        return ($url['scheme'] ?? null) === 'https'
            && Str::contains($host, '.')
            && ! Str::endsWith($host, ['.test', '.localhost', '.local'])
            && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /**
     * A link to one media file of a post that works without signing in and stops working after two hours.
     */
    public function publicUrl(SocialMediaPost $post, int $index): string
    {
        return rtrim((string) config('services.meta.media_url'), '/').URL::temporarySignedRoute(
            'social-media-media.show',
            now()->addMinutes(self::LINK_MINUTES),
            ['socialMediaPost' => $post->id, 'index' => $index],
            absolute: false,
        );
    }

    /**
     * Delete the given files, except those an unpublished post still needs.
     *
     * @param  list<string>  $paths
     */
    public function deleteUnused(array $paths): void
    {
        $this->disk()->delete(array_values(array_diff($paths, $this->neededPaths())));
    }

    /**
     * Delete files that were uploaded a while ago and that no unpublished post needs.
     */
    public function prune(): void
    {
        $expiresBefore = now()->subHours(self::UNUSED_HOURS)->getTimestamp();
        $oldPaths = array_filter(
            $this->disk()->files(self::DIRECTORY),
            fn (string $path): bool => $this->disk()->lastModified($path) < $expiresBefore,
        );

        if ($oldPaths !== []) {
            $this->deleteUnused(array_values($oldPaths));
        }
    }

    /**
     * @return list<string>
     */
    private function neededPaths(): array
    {
        return SocialMediaPost::query()
            ->where('state', '!=', SocialMediaPost::STATE_PUBLISHED)
            ->pluck('media')
            ->flatMap(fn (array $media): array => array_column($media, 'path'))
            ->unique()
            ->values()
            ->all();
    }

    private function jpeg(UploadedFile $file): string
    {
        $size = @getimagesize($file->getRealPath());

        if (! is_array($size) || $size[0] < 1 || $size[1] < 1) {
            throw new MetaException("The image {$file->getClientOriginalName()} could not be read.");
        }

        if ($file->getMimeType() === 'image/gif') {
            throw new MetaException('GIF images cannot be posted to Facebook and Instagram. Use a JPG, PNG or WEBP image, or an MP4 video.');
        }

        if ($size[0] * $size[1] > self::MAX_IMAGE_PIXELS) {
            throw new MetaException("The image {$file->getClientOriginalName()} is too large. Use at most 50 megapixels.");
        }

        $source = @imagecreatefromstring($file->getContent());

        if (! $source instanceof GdImage) {
            throw new MetaException("The image {$file->getClientOriginalName()} could not be read.");
        }

        $scale = min(1, self::MAX_IMAGE_SIDE / max($size[0], $size[1]));
        $width = max(1, (int) round($size[0] * $scale));
        $height = max(1, (int) round($size[1] * $scale));
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        unset($source);

        ob_start();
        imagejpeg($this->upright($canvas, $file), null, self::JPEG_QUALITY);

        return (string) ob_get_clean();
    }

    /**
     * Phones store the camera's rotation separately, and it is lost when the image is saved again.
     */
    private function upright(GdImage $image, UploadedFile $file): GdImage
    {
        if ($file->getMimeType() !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $image;
        }

        $orientation = (@exif_read_data($file->getRealPath()) ?: [])['Orientation'] ?? 1;
        $degrees = match ($orientation) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };

        return $degrees === 0 ? $image : (imagerotate($image, $degrees, 0) ?: $image);
    }

    private function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }
}
