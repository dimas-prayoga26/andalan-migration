<?php

namespace Tests\Feature;

use App\Services\MailAttachmentCompressor;
use GdImage;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class MailAttachmentCompressorTest extends TestCase
{
    public function test_wide_image_becomes_a_smaller_jpeg_of_at_most_2560_pixels_wide(): void
    {
        $png = $this->noisePng(2600, 400);

        $result = $this->gdCompressor()->compress($png, 'Technical Test - Kreatif.png');

        $this->assertNotNull($result);
        $this->assertSame('Technical Test - Kreatif.jpg', $result['filename']);
        $this->assertSame('image/jpeg', $result['content_type']);
        $this->assertLessThan(strlen($png) * 0.9, strlen($result['content']));
        $this->assertSame([2560, 394, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($result['content']), 0, 3));
    }

    public function test_image_that_would_not_get_clearly_smaller_is_kept(): void
    {
        ob_start();
        imagejpeg($this->noiseImage(800, 600), null, 40);
        $jpeg = (string) ob_get_clean();

        $this->assertNull($this->gdCompressor()->compress($jpeg, 'foto.jpg'));
    }

    public function test_imagemagick_reads_only_the_detected_format_and_resizes_within_limits(): void
    {
        Process::fake(function (PendingProcess $process) {
            imagejpeg($this->noiseImage(400, 100), substr((string) end($process->command), strlen('jpeg:')), 30);

            return Process::result();
        });

        $result = (new MailAttachmentCompressor('/usr/bin/convert', null, false))->compress($this->noisePng(800, 200), 'banner.png');

        $this->assertSame('banner.jpg', $result['filename'] ?? null);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command[0] === '/usr/bin/convert'
            && preg_grep('~^png:.+\[0\]$~', $process->command) !== []
            && in_array('2560x>', $process->command, true)
            && in_array('16000000@>', $process->command, true)
            && in_array('-strip', $process->command, true));
    }

    public function test_pdf_is_rewritten_by_ghostscript(): void
    {
        Process::fake(function (PendingProcess $process) {
            foreach ($process->command as $argument) {
                if (str_starts_with($argument, '-sOutputFile=')) {
                    file_put_contents(substr($argument, strlen('-sOutputFile=')), "%PDF-1.5\nsmall\n%%EOF\n");
                }
            }

            return Process::result();
        });

        $result = (new MailAttachmentCompressor(null, '/usr/bin/gs', false))->compress("%PDF-1.4\n".str_repeat('0', 50_000), 'cv.pdf');

        $this->assertSame(['filename' => 'cv.pdf', 'content_type' => 'application/pdf'], array_intersect_key($result ?? [], ['filename' => 1, 'content_type' => 1]));
        Process::assertRan(fn (PendingProcess $process): bool => in_array('-dSAFER', $process->command, true)
            && in_array('-dPDFSETTINGS=/ebook', $process->command, true));
    }

    public function test_signed_pdf_and_other_files_are_never_touched(): void
    {
        Process::fake();
        $compressor = new MailAttachmentCompressor('/usr/bin/convert', '/usr/bin/gs', false);

        $this->assertNull($compressor->compress("%PDF-1.4\n<< /Type /Sig /ByteRange [0 1 2 3] >>\n".str_repeat('0', 50_000), 'kontrak.pdf'));
        $this->assertNull($compressor->compress(random_bytes(50_000), 'arsip.zip'));
        Process::assertNothingRan();
    }

    private function gdCompressor(): MailAttachmentCompressor
    {
        return new MailAttachmentCompressor(null, null, false);
    }

    private function noisePng(int $width, int $height): string
    {
        ob_start();
        imagepng($this->noiseImage($width, $height));

        return (string) ob_get_clean();
    }

    private function noiseImage(int $width, int $height): GdImage
    {
        mt_srand($width * $height);
        $image = imagecreatetruecolor($width, $height);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }

        return $image;
    }
}
