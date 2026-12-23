<?php

namespace App\Services\Meta;

use App\Services\SocialMedia\SocialMediaException;
use Illuminate\Support\Str;

/**
 * A Meta request that could not be made or that Meta rejected, with a message that is safe to show in the CMS.
 */
class MetaException extends SocialMediaException
{
    /**
     * Meta error codes for rate limits, temporary outages and media that is not ready yet.
     */
    private const TEMPORARY_CODES = [1, 2, 4, 17, 32, 341, 613, 9007];

    /**
     * Meta error codes that do not tell whether the request was carried out.
     */
    private const UNKNOWN_CODES = [1, 2];

    private const INVALID_TOKEN_CODE = 190;

    /**
     * Meta error codes for a permission that was not given during the sign-in.
     */
    private const PERMISSION_CODES = [10, 200];

    /**
     * Code and subcode for an object that does not exist, or that the token may not see.
     */
    private const MISSING_OBJECT_CODES = [100, 33];

    /**
     * @param  bool  $isTemporary  The same request may succeed later
     * @param  bool  $isOutcomeUnknown  Meta may have carried out the request even though no clear answer came back
     * @param  bool  $isTokenInvalid  The channel has to be connected again
     * @param  bool  $isPermissionMissing  The sign-in did not include the permission this request needs
     * @param  bool  $isObjectMissing  The object does not exist or the token may not see it
     */
    public function __construct(
        string $message,
        public readonly bool $isTemporary = false,
        public readonly bool $isOutcomeUnknown = false,
        public readonly bool $isTokenInvalid = false,
        public readonly bool $isPermissionMissing = false,
        public readonly bool $isObjectMissing = false,
    ) {
        parent::__construct($message);
    }

    public static function notConfigured(): self
    {
        return new self('Meta is not configured yet. Fill in META_APP_ID and META_APP_SECRET in the .env file.');
    }

    public static function unreachable(): self
    {
        return new self('Meta could not be reached. Try again later.', isTemporary: true, isOutcomeUnknown: true);
    }

    public static function unexpectedResponse(): self
    {
        return new self('Meta returned a response the CMS could not read.', isOutcomeUnknown: true);
    }

    /**
     * @param  array<string, mixed>  $error  The "error" object of a Graph API response
     */
    public static function rejected(int $status, array $error): self
    {
        $code = is_numeric($error['code'] ?? null) ? (int) $error['code'] : null;

        if ($code === self::INVALID_TOKEN_CODE) {
            return new self('The connection to Meta is no longer valid. Click Add Social Media in the Hub and sign in to Meta again to renew it.', isTokenInvalid: true);
        }

        $reason = collect([$error['error_user_msg'] ?? null, $error['message'] ?? null])
            ->first(fn (mixed $text): bool => is_string($text) && trim($text) !== '');

        return new self(
            "Meta returned an error (HTTP {$status}).".($reason === null ? '' : ' '.Str::limit(trim($reason), 300)),
            isTemporary: $status >= 500 || ($error['is_transient'] ?? false) === true || in_array($code, self::TEMPORARY_CODES, true),
            isOutcomeUnknown: $status >= 500 || in_array($code, self::UNKNOWN_CODES, true),
            isPermissionMissing: in_array($code, self::PERMISSION_CODES, true),
            isObjectMissing: [$code, (int) ($error['error_subcode'] ?? 0)] === self::MISSING_OBJECT_CODES,
        );
    }
}
