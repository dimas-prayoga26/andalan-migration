<?php

namespace Tests\Unit;

use App\Services\MailInboxService;
use App\Services\SimpleImapClient;
use App\Support\Mail\MimeAttachmentRewriter;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class MimeAttachmentRewriterTest extends TestCase
{
    private const MIN_BYTES = 1000;

    public function test_large_attachment_is_replaced_and_everything_else_is_kept_byte_for_byte(): void
    {
        $largeImage = str_repeat('P', 5000);
        $smallPdf = '%PDF-1.4 small';
        $raw = $this->rawEmail($largeImage, $smallPdf, 'Content-Type: image/png; name="Kreatif.png"');
        $compressedNames = [];

        $result = (new MimeAttachmentRewriter)->rewrite($raw, self::MIN_BYTES, function (string $content, string $filename) use (&$compressedNames): array {
            $compressedNames[] = $filename;

            return ['content' => 'JPEG-DATA', 'filename' => 'Kreatif.jpg', 'content_type' => 'image/jpeg'];
        });

        $this->assertNotNull($result);
        $this->assertSame(['Kreatif.png'], $compressedNames);
        $this->assertSame([['filename' => 'Kreatif.jpg', 'original_size' => 5000, 'new_size' => 9]], $result['attachments']);
        $this->assertStringStartsWith(MimeAttachmentRewriter::MARKER_HEADER.': 1 lampiran dikompres, ukuran asli 5000 byte'."\r\n", $result['raw']);
        $this->assertStringContainsString($this->textParts(), $result['raw']);
        $this->assertStringContainsString($this->pdfPart($smallPdf), $result['raw']);
        $this->assertStringContainsString("Content-Type: image/jpeg; name=\"Kreatif.jpg\"\r\nContent-Disposition: attachment; filename=\"Kreatif.jpg\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('JPEG-DATA')."\r\n--outer\r\n", $result['raw']);
        $this->assertStringNotContainsString("\n\n", str_replace("\r\n", '', $result['raw']));

        $parsed = $this->parseLikeSiap($result['raw']);
        $this->assertStringContainsString('Halo, terlampir hasil test.', $parsed['body']);
        $this->assertSame(['Kreatif.jpg', 'cv.pdf'], array_column($parsed['attachments'], 'filename'));
        $this->assertSame([9, strlen($smallPdf)], array_column($parsed['attachments'], 'size'));
    }

    public function test_encoded_filename_is_decoded_and_written_back_safely(): void
    {
        $encodedName = '=?UTF-8?B?'.base64_encode('Désain akhir.png').'?=';
        $raw = $this->rawEmail(str_repeat('P', 5000), '%PDF-1.4', 'Content-Type: image/png; name="'.$encodedName.'"');
        $receivedName = null;

        $result = (new MimeAttachmentRewriter)->rewrite($raw, self::MIN_BYTES, function (string $content, string $filename) use (&$receivedName): array {
            $receivedName = $filename;

            return ['content' => 'JPEG', 'filename' => 'Désain akhir.jpg', 'content_type' => 'image/jpeg'];
        });

        $this->assertSame('Kreatif.png', $receivedName, 'Content-Disposition filename wins over the Content-Type name.');
        $this->assertStringContainsString('filename="=?UTF-8?B?'.base64_encode('Désain akhir.jpg').'?="', $result['raw'] ?? '');
        $this->assertSame('Désain akhir.jpg', $this->parseLikeSiap($result['raw'])['attachments'][0]['filename']);
    }

    public function test_message_without_large_attachments_is_left_alone(): void
    {
        $raw = $this->rawEmail(str_repeat('P', 500), '%PDF-1.4', 'Content-Type: image/png; name="Kreatif.png"');

        $result = (new MimeAttachmentRewriter)->rewrite($raw, self::MIN_BYTES, fn (): array => $this->fail('Small attachments must not be compressed.'));

        $this->assertNull($result);
    }

    public function test_attachment_that_cannot_be_compressed_leaves_the_message_alone(): void
    {
        $raw = $this->rawEmail(str_repeat('P', 5000), '%PDF-1.4', 'Content-Type: image/png; name="Kreatif.png"');

        $this->assertNull((new MimeAttachmentRewriter)->rewrite($raw, self::MIN_BYTES, fn (): ?array => null));
    }

    private function rawEmail(string $image, string $pdf, string $imageContentType): string
    {
        return implode("\r\n", [
            'From: Rizki <rizki@example.test>',
            'To: recruitment@rnb.co.id',
            'Subject: Pengumpulan Technical Test',
            'Message-ID: <technical-test@example.test>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="outer"',
            '',
            'This is a multi-part message in MIME format.',
            $this->textParts(),
            '--outer',
            $imageContentType,
            'Content-Disposition: attachment;',
            ' filename="Kreatif.png"',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($image), 76, "\r\n")),
            $this->pdfPart($pdf),
            '--outer--',
            '',
        ]);
    }

    private function textParts(): string
    {
        return implode("\r\n", [
            '--outer',
            'Content-Type: multipart/alternative; boundary="inner"',
            '',
            '--inner',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Halo, terlampir hasil test.',
            '--inner',
            'Content-Type: text/html; charset=UTF-8',
            '',
            '<p>Halo, terlampir hasil test.</p>',
            '--inner--',
            '',
        ]);
    }

    private function pdfPart(string $pdf): string
    {
        return implode("\r\n", [
            '--outer',
            'Content-Type: application/pdf; name="cv.pdf"',
            'Content-Disposition: attachment; filename="cv.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode($pdf),
        ]);
    }

    /**
     * Reads the message with the same parser the Email page uses (which receives lines joined by "\n").
     *
     * @return array{body: string, attachments: list<array<string, mixed>>}
     */
    private function parseLikeSiap(string $raw): array
    {
        // SimpleImapClient lives in the MailInboxService file.
        class_exists(MailInboxService::class);
        $client = new SimpleImapClient('localhost', 993, 'ssl', 'recruitment@rnb.co.id', 'secret');
        [$headers, $body] = (new ReflectionMethod($client, 'splitRawMessage'))->invoke($client, str_replace("\r\n", "\n", $raw));

        return (new ReflectionMethod($client, 'messageContent'))->invoke($client, $headers, $body);
    }
}
