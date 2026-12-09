<?php

namespace App\Support\Mail;

/**
 * Replaces large attachments inside a raw email. Every other byte of the message stays as it was: headers,
 * text, HTML and small attachments are copied untouched, only the rewritten parts get new headers and body.
 */
class MimeAttachmentRewriter
{
    private const MAX_DEPTH = 10;

    /**
     * Header added to a rewritten message, telling readers why the attachments differ from what was sent.
     */
    public const MARKER_HEADER = 'X-Siap-Attachments-Compressed';

    /**
     * @param  callable(string, string): (array{content: string, filename: string, content_type: string}|null)  $compress
     *                                                                                                                     gets the decoded attachment and its filename
     * @return array{raw: string, attachments: list<array{filename: string, original_size: int, new_size: int}>}|null
     *                                                                                                                null when nothing was replaced
     */
    public function rewrite(string $rawMessage, int $minAttachmentBytes, callable $compress): ?array
    {
        $eol = str_contains($rawMessage, "\r\n") ? "\r\n" : "\n";
        $replaced = [];
        $rewritten = $this->rewriteEntity($rawMessage, $eol, $minAttachmentBytes, $compress, $replaced, 0);

        if ($replaced === []) {
            return null;
        }

        $originalSize = array_sum(array_column($replaced, 'original_size'));
        $marker = self::MARKER_HEADER.': '.count($replaced).' lampiran dikompres, ukuran asli '.$originalSize.' byte'.$eol;

        return ['raw' => $marker.$rewritten, 'attachments' => $replaced];
    }

    /**
     * @param  list<array{filename: string, original_size: int, new_size: int}>  $replaced
     */
    private function rewriteEntity(string $entity, string $eol, int $minAttachmentBytes, callable $compress, array &$replaced, int $depth): string
    {
        [$headers, $separator, $body] = $this->splitEntity($entity);

        if ($separator === '') {
            return $entity;
        }

        $contentType = $this->headerField($headers, 'Content-Type') ?? 'text/plain';

        if (preg_match('~^\s*multipart/~i', $contentType) === 1) {
            $boundary = $this->parameter($contentType, 'boundary');

            return $boundary !== null && $depth < self::MAX_DEPTH
                ? $headers.$separator.$this->rewriteMultipartBody($body, $boundary, $eol, $minAttachmentBytes, $compress, $replaced, $depth + 1)
                : $entity;
        }

        $disposition = $this->headerField($headers, 'Content-Disposition') ?? '';
        $filename = $this->parameter($disposition, 'filename') ?? $this->parameter($contentType, 'name');

        if ($filename === null || preg_match('~^\s*(text|message)/~i', $contentType) === 1) {
            return $entity;
        }

        $trailingBreak = preg_match('~\r?\n$~', $body, $matches) === 1 ? $matches[0] : '';
        $content = $this->decodeBody($headers, $body);

        if ($content === null || strlen($content) <= $minAttachmentBytes) {
            return $entity;
        }

        $result = $compress($content, $filename);

        if ($result === null) {
            return $entity;
        }

        $replaced[] = ['filename' => $result['filename'], 'original_size' => strlen($content), 'new_size' => strlen($result['content'])];
        $dispositionType = preg_match('~^\s*inline~i', $disposition) === 1 ? 'inline' : 'attachment';

        $headers = $this->replaceHeader($headers, 'Content-Type', $result['content_type'].'; '.$this->encodeParameter('name', $result['filename']), $eol);
        $headers = $this->replaceHeader($headers, 'Content-Disposition', $dispositionType.'; '.$this->encodeParameter('filename', $result['filename']), $eol);
        $headers = $this->replaceHeader($headers, 'Content-Transfer-Encoding', 'base64', $eol);

        return $headers.$separator.rtrim(chunk_split(base64_encode($result['content']), 76, $eol)).$trailingBreak;
    }

    /**
     * Walks the parts between boundary lines, keeping the preamble, the delimiters and the epilogue as they are.
     *
     * @param  list<array{filename: string, original_size: int, new_size: int}>  $replaced
     */
    private function rewriteMultipartBody(string $body, string $boundary, string $eol, int $minAttachmentBytes, callable $compress, array &$replaced, int $depth): string
    {
        $pattern = '~(?:^|\r?\n)--'.preg_quote($boundary, '~').'(--)?[ \t]*(?=\r?\n|$)~';

        if (preg_match_all($pattern, $body, $delimiters, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) < 2) {
            return $body;
        }

        $result = '';
        $cursor = 0;

        foreach ($delimiters as $index => $delimiter) {
            [$delimiterText, $offset] = $delimiter[0];
            $part = substr($body, $cursor, $offset - $cursor);
            $result .= $index === 0 ? $part : $this->rewriteEntity($part, $eol, $minAttachmentBytes, $compress, $replaced, $depth);
            $result .= $delimiterText;
            $cursor = $offset + strlen($delimiterText);

            if (preg_match('~\G\r?\n~', $body, $lineBreak, 0, $cursor) === 1) {
                $result .= $lineBreak[0];
                $cursor += strlen($lineBreak[0]);
            }

            if (($delimiter[1][0] ?? '') === '--') {
                return $result.substr($body, $cursor);
            }
        }

        // No closing delimiter: whatever follows the last one is a part too.
        return $result.$this->rewriteEntity(substr($body, $cursor), $eol, $minAttachmentBytes, $compress, $replaced, $depth);
    }

    /**
     * @return array{0: string, 1: string, 2: string} headers, the blank line after them, body
     */
    private function splitEntity(string $entity): array
    {
        if (preg_match('~^\r?\n~', $entity, $matches) === 1) {
            return ['', $matches[0], substr($entity, strlen($matches[0]))];
        }

        if (preg_match('~\r?\n\r?\n~', $entity, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return [$entity, '', ''];
        }

        [$separator, $offset] = $matches[0];

        return [substr($entity, 0, $offset), $separator, substr($entity, $offset + strlen($separator))];
    }

    private function headerField(string $headers, string $name): ?string
    {
        if (preg_match('~^'.preg_quote($name, '~').':([^\r\n]*(?:\r?\n[ \t][^\r\n]*)*)~mi', $headers, $matches) !== 1) {
            return null;
        }

        return trim(preg_replace('~\r?\n[ \t]+~', ' ', $matches[1]) ?? $matches[1]);
    }

    private function replaceHeader(string $headers, string $name, string $value, string $eol): string
    {
        // [^\r\n] instead of "." so the line break of the last folded line stays as it was.
        $pattern = '~^'.preg_quote($name, '~').':[^\r\n]*(?:\r?\n[ \t][^\r\n]*)*~mi';
        $field = $name.': '.$value;

        if (preg_match($pattern, $headers) === 1) {
            return (string) preg_replace_callback($pattern, static fn (): string => $field, $headers, 1);
        }

        return $headers === '' ? $field : $headers.$eol.$field;
    }

    /**
     * Reads name="..." and the RFC 2231 forms name*=charset''value and name*0*=..., decoding encoded words.
     */
    private function parameter(string $headerValue, string $name): ?string
    {
        $quotedName = preg_quote($name, '~');

        if (preg_match_all('~;\s*'.$quotedName.'\*(\d+)?(\*)?\s*=\s*("[^"]*"|[^;]*)~i', $headerValue, $sections, PREG_SET_ORDER) > 0) {
            usort($sections, static fn (array $left, array $right): int => (int) $left[1] <=> (int) $right[1]);
            $value = '';
            $charset = 'UTF-8';

            foreach ($sections as $position => $section) {
                $piece = trim($section[3], " \t\"");

                if ($section[2] === '*' || ! isset($section[1]) || $section[1] === '') {
                    if ($position === 0 && preg_match("~^([^']*)'[^']*'(.*)$~", $piece, $parts) === 1) {
                        $charset = $parts[1] !== '' ? $parts[1] : $charset;
                        $piece = $parts[2];
                    }

                    $piece = rawurldecode($piece);
                }

                $value .= $piece;
            }

            $converted = @mb_convert_encoding($value, 'UTF-8', $charset);

            return $value !== '' ? (is_string($converted) ? $converted : $value) : null;
        }

        if (preg_match('~;\s*'.$quotedName.'\s*=\s*("((?:[^"\\\\]|\\\\.)*)"|[^;\s]+)~i', $headerValue, $matches) !== 1) {
            return null;
        }

        $value = isset($matches[2]) && $matches[1][0] === '"' ? stripslashes($matches[2]) : $matches[1];
        $value = trim(mb_decode_mimeheader($value));

        return $value !== '' ? $value : null;
    }

    /**
     * Non-ASCII names are written as an encoded word: mail clients and the Email page read it,
     * while the Email page loses accented letters of the RFC 2231 name*= form.
     */
    private function encodeParameter(string $name, string $value): string
    {
        if (preg_match('~^[\x20-\x7E]*$~', $value) === 1) {
            return $name.'="'.addcslashes($value, '"\\').'"';
        }

        return $name.'="=?UTF-8?B?'.base64_encode($value).'?="';
    }

    private function decodeBody(string $headers, string $body): ?string
    {
        $encoding = strtolower($this->headerField($headers, 'Content-Transfer-Encoding') ?? '7bit');

        return match ($encoding) {
            'base64' => ($decoded = base64_decode((string) preg_replace('~[^A-Za-z0-9+/=]~', '', $body), true)) === false ? null : $decoded,
            'quoted-printable' => quoted_printable_decode($body),
            '7bit', '8bit', 'binary' => $body,
            default => null,
        };
    }
}
