<?php

namespace App\Services;

use GdImage;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Makes email attachments smaller: images become JPEGs of at most 2560 px wide, PDFs are rewritten by
 * Ghostscript at 150 dpi. Returns null whenever the result would not be clearly smaller, or the file
 * cannot be compressed safely; the caller then keeps the original.
 */
class MailAttachmentCompressor
{
    public const MAX_WIDTH = 2560;

    public const MAX_PIXELS = 16_000_000;

    private const JPEG_QUALITY = 82;

    /**
     * A compressed copy is used only when it is at most this share of the original size.
     */
    private const MAX_COMPRESSED_RATIO = 0.9;

    /**
     * Larger sources take minutes or gigabytes even with ImageMagick; they are left as they are.
     */
    private const MAX_SOURCE_PIXELS = 250_000_000;

    private const PROCESS_TIMEOUT_SECONDS = 180;

    /**
     * Image types that can be re-encoded, with the ImageMagick coder that reads them.
     */
    private const IMAGE_CODERS = [
        IMAGETYPE_JPEG => 'jpeg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_BMP => 'bmp',
    ];

    /**
     * Encrypted, digitally signed or fillable PDFs: a rewrite would break them.
     */
    private const PDF_MARKERS_TO_KEEP = ['/Encrypt', '/ByteRange', '/AcroForm'];

    private const IMAGEMAGICK_CANDIDATES = ['/usr/bin/magick', '/usr/local/bin/magick', '/usr/bin/convert', '/usr/local/bin/convert'];

    private const GHOSTSCRIPT_CANDIDATES = ['/usr/bin/gs', '/usr/local/bin/gs'];

    /**
     * Binaries are detected on Linux when not given. Windows is never searched: its convert.exe is a disk tool.
     */
    public function __construct(
        private ?string $imagemagickBinary = null,
        private ?string $ghostscriptBinary = null,
        bool $detectBinaries = true,
    ) {
        if ($detectBinaries && PHP_OS_FAMILY !== 'Windows') {
            $this->imagemagickBinary ??= $this->firstExecutable(self::IMAGEMAGICK_CANDIDATES);
            $this->ghostscriptBinary ??= $this->firstExecutable(self::GHOSTSCRIPT_CANDIDATES);
        }
    }

    /**
     * @return array{content: string, filename: string, content_type: string}|null
     */
    public function compress(string $content, string $filename): ?array
    {
        try {
            $imageInfo = @getimagesizefromstring($content);

            if (is_array($imageInfo) && isset(self::IMAGE_CODERS[$imageInfo[2]])) {
                return $this->compressImage($content, $filename, $imageInfo[0], $imageInfo[1], $imageInfo[2]);
            }

            if (str_contains(substr($content, 0, 1024), '%PDF-')) {
                return $this->compressPdf($content, $filename);
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return null;
    }

    /**
     * @return array{content: string, filename: string, content_type: string}|null
     */
    private function compressImage(string $content, string $filename, int $width, int $height, int $type): ?array
    {
        if ($width * $height > self::MAX_SOURCE_PIXELS) {
            return null;
        }

        $compressed = $this->withTemporaryFiles($content, function (string $source, string $target) use ($type, $width, $height): bool {
            return $this->imagemagickBinary !== null
                ? $this->resizeWithImagemagick($source, $target, $type, $width, $height)
                : $this->resizeWithGd($source, $target, $type, $width, $height);
        });

        return $this->smallerResult($content, $compressed, $this->jpegName($filename), 'image/jpeg');
    }

    /**
     * @return array{content: string, filename: string, content_type: string}|null
     */
    private function compressPdf(string $content, string $filename): ?array
    {
        if ($this->ghostscriptBinary === null) {
            return null;
        }

        foreach (self::PDF_MARKERS_TO_KEEP as $marker) {
            if (str_contains($content, $marker)) {
                return null;
            }
        }

        $compressed = $this->withTemporaryFiles($content, fn (string $source, string $target): bool => $this->runProcess([
            (string) $this->ghostscriptBinary,
            '-q',
            '-dSAFER',
            '-dBATCH',
            '-dNOPAUSE',
            '-sDEVICE=pdfwrite',
            '-dCompatibilityLevel=1.5',
            '-dPDFSETTINGS=/ebook',
            '-dDetectDuplicateImages=true',
            '-dAutoRotatePages=/None',
            '-sOutputFile='.$target,
            $source,
        ]));

        if ($compressed !== null && ! str_contains(substr($compressed, 0, 1024), '%PDF-')) {
            return null;
        }

        return $this->smallerResult($content, $compressed, $filename, 'application/pdf');
    }

    private function resizeWithImagemagick(string $source, string $target, int $type, int $width, int $height): bool
    {
        // EXIF rotation can swap the sides, so the JPEG decode hint covers both orientations.
        $decodeSide = max(...$this->targetSize($width, $height), ...$this->targetSize($height, $width));

        return $this->runProcess([
            (string) $this->imagemagickBinary,
            '-limit', 'memory', '256MiB',
            '-limit', 'map', '512MiB',
            '-limit', 'disk', '2GiB',
            '-limit', 'time', (string) self::PROCESS_TIMEOUT_SECONDS,
            ...($type === IMAGETYPE_JPEG ? ['-define', "jpeg:size={$decodeSide}x{$decodeSide}"] : []),
            // The explicit coder makes ImageMagick read only the format that was detected.
            self::IMAGE_CODERS[$type].':'.$source.'[0]',
            '-auto-orient',
            '-resize', self::MAX_WIDTH.'x>',
            '-resize', self::MAX_PIXELS.'@>',
            '-background', 'white',
            '-alpha', 'remove',
            '-alpha', 'off',
            '-colorspace', 'sRGB',
            '-strip',
            '-sampling-factor', '4:2:0',
            '-interlace', 'JPEG',
            '-quality', (string) self::JPEG_QUALITY,
            'jpeg:'.$target,
        ]);
    }

    private function resizeWithGd(string $source, string $target, int $type, int $width, int $height): bool
    {
        if ($width * $height > $this->gdAffordablePixels($type)) {
            return false;
        }

        $image = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($source),
            IMAGETYPE_PNG => @imagecreatefrompng($source),
            IMAGETYPE_WEBP => @imagecreatefromwebp($source),
            IMAGETYPE_BMP => @imagecreatefrombmp($source),
            default => false,
        };

        if (! $image instanceof GdImage) {
            return false;
        }

        $orientation = $type === IMAGETYPE_JPEG ? $this->jpegOrientation($source) : 1;

        // Orientations 5 to 8 are stored on their side: size the canvas for the upright picture, then turn it.
        [$targetWidth, $targetHeight] = $orientation >= 5
            ? array_reverse($this->targetSize($height, $width))
            : $this->targetSize($width, $height);

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        unset($image);

        $canvas = $this->applyOrientation($canvas, $orientation);
        imageinterlace($canvas, true);

        return imagejpeg($canvas, $target, self::JPEG_QUALITY);
    }

    /**
     * @param  callable(string, string): bool  $convert  gets the source and target paths
     */
    private function withTemporaryFiles(string $content, callable $convert): ?string
    {
        $source = $this->temporaryPath();
        $target = $this->temporaryPath();

        try {
            file_put_contents($source, $content);

            if (! $convert($source, $target)) {
                return null;
            }

            clearstatcache(true, $target);

            return is_file($target) && filesize($target) > 0 ? (string) file_get_contents($target) : null;
        } finally {
            @unlink($source);
            @unlink($target);
        }
    }

    /**
     * @return array{content: string, filename: string, content_type: string}|null
     */
    private function smallerResult(string $original, ?string $compressed, string $filename, string $contentType): ?array
    {
        if ($compressed === null || strlen($compressed) > strlen($original) * self::MAX_COMPRESSED_RATIO) {
            return null;
        }

        return ['content' => $compressed, 'filename' => $filename, 'content_type' => $contentType];
    }

    /**
     * @param  list<string>  $command
     */
    private function runProcess(array $command): bool
    {
        try {
            $result = Process::timeout(self::PROCESS_TIMEOUT_SECONDS + 10)->run($command);
        } catch (ProcessTimedOutException) {
            Log::warning('Mail attachment compression timed out.', ['program' => $command[0]]);

            return false;
        }

        if ($result->failed()) {
            Log::warning('Mail attachment compression failed.', [
                'program' => $command[0],
                'exit_code' => $result->exitCode(),
                'error' => Str::limit(trim($result->errorOutput()), 500),
            ]);

            return false;
        }

        return true;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function targetSize(int $width, int $height): array
    {
        $scale = min(1.0, self::MAX_WIDTH / $width, sqrt(self::MAX_PIXELS / ($width * $height)));

        return [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
    }

    /**
     * GD decodes into PHP memory: 4 bytes per pixel, plus a raw row buffer for PNG.
     */
    private function gdAffordablePixels(int $type): int
    {
        $memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));

        if ($memoryLimit <= 0) {
            return self::MAX_SOURCE_PIXELS;
        }

        $availableBytes = $memoryLimit - memory_get_usage(true) - 64 * 1024 * 1024;

        return max(0, intdiv($availableBytes, $type === IMAGETYPE_PNG ? 9 : 5));
    }

    private function applyOrientation(GdImage $image, int $orientation): GdImage
    {
        $rotation = match ($orientation) {
            3 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };

        if ($rotation !== 0) {
            $rotated = imagerotate($image, $rotation, 0);
            $image = $rotated instanceof GdImage ? $rotated : $image;
        }

        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        return $image;
    }

    private function jpegOrientation(string $path): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data($path, 'IFD0');
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    private function jpegName(string $filename): string
    {
        $baseName = pathinfo($filename, PATHINFO_FILENAME);

        return ($baseName !== '' ? $baseName : 'gambar').'.jpg';
    }

    /**
     * Not tempnam(): on Windows it keeps only three letters of the prefix.
     */
    private function temporaryPath(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mail-attachment-'.Str::random(20);
        $handle = @fopen($path, 'x');

        if ($handle === false) {
            throw new RuntimeException('Cannot create a temporary file for attachment compression.');
        }

        fclose($handle);

        return $path;
    }

    /**
     * @param  list<string>  $candidates
     */
    private function firstExecutable(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (@is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
