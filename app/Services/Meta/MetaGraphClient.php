<?php

namespace App\Services\Meta;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Sends requests to the Meta Graph API and turns every failure into a MetaException.
 */
class MetaGraphClient
{
    private const GRAPH_HOST = 'https://graph.facebook.com';

    private const VIDEO_HOST = 'https://graph-video.facebook.com';

    private const UPLOAD_TIMEOUT_SECONDS = 180;

    public function isConfigured(): bool
    {
        return filled(config('services.meta.app_id')) && filled(config('services.meta.app_secret'));
    }

    /**
     * The Meta sign-in page, which sends the browser back to the redirect URL with a code.
     *
     * @param  list<string>  $scopes
     */
    public function loginUrl(string $redirectUrl, string $state, array $scopes): string
    {
        $this->ensureConfigured();

        return 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query([
            'client_id' => (string) config('services.meta.app_id'),
            'redirect_uri' => $redirectUrl,
            'state' => $state,
            'response_type' => 'code',
            'auth_type' => 'rerequest',
            'scope' => implode(',', $scopes),
        ]);
    }

    /**
     * Exchange the code of a finished sign-in for a long-lived user token. Page tokens read with it do not expire by date.
     */
    public function userToken(string $code, string $redirectUrl): string
    {
        $shortLivedToken = $this->accessToken(['redirect_uri' => $redirectUrl, 'code' => $code]);

        return $this->accessToken(['grant_type' => 'fb_exchange_token', 'fb_exchange_token' => $shortLivedToken]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query, string $token): array
    {
        return $this->send(fn (PendingRequest $request): Response => $request->get($this->url($path), [...$query, ...$this->proof($token)]), $token);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function post(string $path, array $data, string $token): array
    {
        return $this->send(fn (PendingRequest $request): Response => $request->asForm()->post($this->url($path), [...$data, ...$this->proof($token)]), $token);
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(string $path, string $token): array
    {
        return $this->send(fn (PendingRequest $request): Response => $request->asForm()->delete($this->url($path), $this->proof($token)), $token);
    }

    /**
     * Send a file from disk without loading it into memory.
     *
     * @param  array<string, string>  $data
     * @return array<string, mixed>
     */
    public function upload(string $path, string $filePath, array $data, string $token, bool $isVideo = false): array
    {
        $file = @fopen($filePath, 'rb');

        if ($file === false) {
            throw new MetaException('A media file of this post is missing on the server.');
        }

        try {
            return $this->send(fn (PendingRequest $request): Response => $request
                ->timeout(self::UPLOAD_TIMEOUT_SECONDS)
                ->attach('source', $file, basename($filePath))
                ->post($this->url($path, $isVideo ? self::VIDEO_HOST : self::GRAPH_HOST), [...$data, ...$this->proof($token)]), $token);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    /**
     * @param  array<string, string>  $query
     */
    private function accessToken(array $query): string
    {
        $token = $this->send(fn (PendingRequest $request): Response => $request->get($this->url('oauth/access_token'), [
            'client_id' => (string) config('services.meta.app_id'),
            'client_secret' => (string) config('services.meta.app_secret'),
            ...$query,
        ]))['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw MetaException::unexpectedResponse();
        }

        return $token;
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @return array<string, mixed>
     */
    private function send(callable $call, ?string $token = null): array
    {
        $this->ensureConfigured();

        $request = Http::acceptJson()->timeout(max(1, (int) config('services.meta.timeout', 30)));

        try {
            $response = $call($token === null ? $request : $request->withToken($token));
        } catch (ConnectionException) {
            throw MetaException::unreachable();
        }

        $body = $response->json();
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : null;

        if ($response->failed() || $error !== null) {
            throw MetaException::rejected($response->status(), $error ?? []);
        }

        if (! is_array($body)) {
            throw MetaException::unexpectedResponse();
        }

        return $body;
    }

    private function ensureConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw MetaException::notConfigured();
        }
    }

    /**
     * Proves to Meta that the call comes from the server that holds the app secret.
     *
     * @return array{appsecret_proof: string}
     */
    private function proof(string $token): array
    {
        return ['appsecret_proof' => hash_hmac('sha256', $token, (string) config('services.meta.app_secret'))];
    }

    private function url(string $path, string $host = self::GRAPH_HOST): string
    {
        return $host.'/'.$this->version().'/'.ltrim($path, '/');
    }

    private function version(): string
    {
        return (string) config('services.meta.graph_version', 'v27.0');
    }
}
