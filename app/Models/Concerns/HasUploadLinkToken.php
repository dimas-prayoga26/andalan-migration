<?php

namespace App\Models\Concerns;

/**
 * The link token is derived from the request id and the app key, so the "Copy Link" button
 * can rebuild it while the database only stores its hash.
 */
trait HasUploadLinkToken
{
    public function linkToken(): string
    {
        return hash_hmac('sha256', $this->getTable().'|'.$this->getKey(), (string) config('app.key'));
    }

    public function linkTokenHash(): string
    {
        return hash('sha256', $this->linkToken());
    }

    /**
     * Requests created before links carried a token store an unrelated random hash.
     */
    public function hasLinkToken(): bool
    {
        return hash_equals($this->linkTokenHash(), (string) $this->token_hash);
    }
}
