<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One inbox message checked by mail-business:compress-attachments. A replaced message keeps its old UID
 * here with new_uid pointing at the compressed copy, so old links still find it.
 */
class MailAttachmentCompression extends Model
{
    public const STATUS_COMPRESSED = 'compressed';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_FAILED = 'failed';

    /**
     * The compressed copy itself: recorded so it is never processed again.
     */
    public const STATUS_RESULT = 'result';

    public const MAX_ATTEMPTS = 3;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'uid' => 'integer',
            'new_uid' => 'integer',
            'original_size' => 'integer',
            'compressed_size' => 'integer',
            'attempts' => 'integer',
        ];
    }

    public function mailBusinessAccount(): BelongsTo
    {
        return $this->belongsTo(MailAccessAccount::class, 'mail_business_account_id', 'id');
    }

    /**
     * The UID that replaced the given one, following repeated replacements.
     */
    public static function currentUidFor(int $mailBusinessAccountId, int $uid): ?int
    {
        $currentUid = null;

        for ($step = 0; $step < 5; $step++) {
            $newUid = static::query()
                ->where('mail_business_account_id', $mailBusinessAccountId)
                ->where('uid', $currentUid ?? $uid)
                ->whereNotNull('new_uid')
                ->value('new_uid');

            if ($newUid === null) {
                break;
            }

            $currentUid = (int) $newUid;
        }

        return $currentUid;
    }
}
