<?php

namespace App\Services\Claude;

use RuntimeException;

/**
 * A Claude request that could not be made or that gave no usable answer, with a message that is safe to show in the CMS.
 */
class ClaudeException extends RuntimeException
{
    public static function notConfigured(): self
    {
        return new self('AI is not configured yet. Fill in ANTHROPIC_API_KEY in the .env file.');
    }

    public static function unreachable(): self
    {
        return new self('Claude could not be reached or took too long to answer. Try again.');
    }

    public static function invalidKey(): self
    {
        return new self('Claude rejected the API key. Check ANTHROPIC_API_KEY.');
    }

    public static function outOfCredit(): self
    {
        return new self('The Claude API credit has run out. Check Billing in the Claude Console.');
    }

    public static function rateLimited(): self
    {
        return new self('Claude is receiving too many requests right now. Try again in a minute.');
    }

    public static function busy(): self
    {
        return new self('Claude is busy right now. Try again in a minute.');
    }

    public static function rejected(int $status): self
    {
        return new self("Claude returned an error (HTTP {$status}).");
    }

    public static function refused(): self
    {
        return new self('Claude could not make this one. Change the wording and try again.');
    }

    public static function unreadableImage(): self
    {
        return new self('Claude returned an image that cannot be shown. Try again.');
    }

    public static function unexpectedResponse(): self
    {
        return new self('Claude returned an answer the CMS could not read. Try again.');
    }
}
