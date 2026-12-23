<?php

namespace App\Services\Postiz;

use App\Services\SocialMedia\SocialMediaException;

/**
 * A Postiz request that could not be made or that Postiz rejected, with a message that is safe to show in the CMS.
 */
class PostizException extends SocialMediaException
{
    public static function notConfigured(): self
    {
        return new self('Postiz is not configured yet. Fill in POSTIZ_API_URL and POSTIZ_API_KEY in the .env file.');
    }

    public static function unreachable(): self
    {
        return new self('Postiz could not be reached. Check POSTIZ_API_URL and make sure the Postiz server is running.');
    }

    public static function unexpectedResponse(): self
    {
        return new self('Postiz returned a response the CMS could not read.');
    }

    public static function rejected(int $status, ?string $reason = null): self
    {
        $message = match ($status) {
            401 => 'Postiz rejected the API key. Check POSTIZ_API_KEY.',
            403 => 'The Postiz API key has no access to this data.',
            404 => 'Postiz could not find the requested data.',
            413 => 'The upload is too large for Postiz.',
            429 => 'The Postiz rate limit has been reached. Try again later.',
            default => "Postiz returned an error (HTTP {$status}).",
        };

        return new self($reason === null ? $message : $message.' '.$reason);
    }
}
