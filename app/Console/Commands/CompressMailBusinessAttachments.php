<?php

namespace App\Console\Commands;

use App\Models\MailAccessAccount;
use App\Models\MailAttachmentCompression;
use App\Models\MailBusinessMessage;
use App\Services\MailAttachmentCompressor;
use App\Services\MailInboxService;
use App\Support\Mail\MimeAttachmentRewriter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('mail-business:compress-attachments {--account= : Only this email address} {--limit=5 : Maximum messages handled per account in one run} {--dry-run : Only report what would be compressed; no mailbox is changed}')]
#[Description('Replace large attachments of company inboxes (accounts with a company) by compressed copies to save mailbox storage')]
class CompressMailBusinessAttachments extends Command
{
    /**
     * Messages and attachments up to this size are left alone.
     */
    public const MIN_ATTACHMENT_BYTES = 1024 * 1024;

    /**
     * No new message is started after this many seconds, so the run fits in the minute before the next one.
     */
    private const TIME_BUDGET_SECONDS = 50;

    /**
     * @var array{replaced: int, saved_bytes: int}
     */
    private array $totals = ['replaced' => 0, 'saved_bytes' => 0];

    public function handle(MailInboxService $mailInbox, MailAttachmentCompressor $compressor, MimeAttachmentRewriter $rewriter): int
    {
        $startedAt = microtime(true);
        $limit = max(1, min(50, (int) $this->option('limit')));
        $isDryRun = (bool) $this->option('dry-run');

        $accounts = MailAccessAccount::query()
            ->active()
            ->whereNotNull('company_id')
            ->when(
                filled($this->option('account')),
                fn ($query) => $query->where('email', mb_strtolower(trim((string) $this->option('account')))),
            )
            ->orderBy('email')
            ->get(['id', 'email']);

        foreach ($accounts as $account) {
            // An account whose domain has no mailbox configured (e.g. an expired domain) is skipped without
            // an error: this runs every minute and would otherwise fill the log.
            if (! $mailInbox->hasInboxFor((string) $account->email)) {
                $this->line("{$account->email}: dilewati, belum ada konfigurasi inbox.");

                continue;
            }

            try {
                $uids = $mailInbox->largeInboxMessageUids((string) $account->email, self::MIN_ATTACHMENT_BYTES);
            } catch (Throwable $exception) {
                report($exception);
                $this->warn("{$account->email}: inbox tidak bisa dibaca ({$exception->getMessage()}).");

                continue;
            }

            foreach (array_slice($this->pendingUids($account, $uids), 0, $limit) as $uid) {
                if (microtime(true) - $startedAt > self::TIME_BUDGET_SECONDS) {
                    break 2;
                }

                $this->compressMessage($mailInbox, $compressor, $rewriter, $account, $uid, $isDryRun);
            }
        }

        $this->info(sprintf(
            '%s selesai. Email %s: %d, ruang dihemat: %s.',
            $isDryRun ? 'Simulasi' : 'Kompres lampiran',
            $isDryRun ? 'yang akan diganti' : 'diganti',
            $this->totals['replaced'],
            $this->formatSize($this->totals['saved_bytes']),
        ));

        return self::SUCCESS;
    }

    /**
     * Newest first, without the messages already handled (failed ones are tried again a few times).
     *
     * @param  list<int>  $uids
     * @return list<int>
     */
    private function pendingUids(MailAccessAccount $account, array $uids): array
    {
        $handled = MailAttachmentCompression::query()
            ->where('mail_business_account_id', $account->id)
            ->where(fn ($query) => $query
                ->where('status', '!=', MailAttachmentCompression::STATUS_FAILED)
                ->orWhere('attempts', '>=', MailAttachmentCompression::MAX_ATTEMPTS))
            ->pluck('uid')
            ->map(fn (mixed $uid): int => (int) $uid)
            ->all();

        $pending = array_values(array_diff($uids, $handled));
        rsort($pending);

        return $pending;
    }

    private function compressMessage(
        MailInboxService $mailInbox,
        MailAttachmentCompressor $compressor,
        MimeAttachmentRewriter $rewriter,
        MailAccessAccount $account,
        int $uid,
        bool $isDryRun,
    ): void {
        $replacedAttachments = [];

        try {
            $result = $mailInbox->replaceInboxMessage(
                (string) $account->email,
                $uid,
                function (string $rawMessage) use ($compressor, $rewriter, $isDryRun, &$replacedAttachments): ?string {
                    $rewritten = $rewriter->rewrite(
                        $rawMessage,
                        self::MIN_ATTACHMENT_BYTES,
                        fn (string $content, string $filename): ?array => $compressor->compress($content, $filename),
                    );

                    $replacedAttachments = $rewritten['attachments'] ?? [];

                    return $isDryRun ? null : ($rewritten['raw'] ?? null);
                },
            );
        } catch (Throwable $exception) {
            report($exception);
            $this->warn("{$account->email} UID {$uid}: gagal ({$exception->getMessage()}).");

            if (! $isDryRun) {
                $record = MailAttachmentCompression::query()->firstOrNew([
                    'mail_business_account_id' => $account->id,
                    'uid' => $uid,
                ]);
                $record->fill([
                    'status' => MailAttachmentCompression::STATUS_FAILED,
                    'attempts' => $record->attempts + 1,
                    'note' => mb_substr($exception->getMessage(), 0, 1000),
                ])->save();
            }

            return;
        }

        $originalSize = array_sum(array_column($replacedAttachments, 'original_size'));
        $newSize = array_sum(array_column($replacedAttachments, 'new_size'));

        if ($replacedAttachments !== []) {
            $this->totals['replaced']++;
            $this->totals['saved_bytes'] += $originalSize - $newSize;
            $this->line(sprintf(
                '%s UID %d: %d lampiran, %s → %s',
                $account->email,
                $uid,
                count($replacedAttachments),
                $this->formatSize($originalSize),
                $this->formatSize($newSize),
            ));
        }

        if ($isDryRun) {
            return;
        }

        $record = [
            'status' => $result['status'] === 'replaced' ? MailAttachmentCompression::STATUS_COMPRESSED : MailAttachmentCompression::STATUS_SKIPPED,
            'new_uid' => $result['new_uid'],
            'original_size' => $result['original_size'] ?: null,
            'compressed_size' => $result['new_size'],
            'note' => match ($result['status']) {
                'not_owned' => 'Email untuk alamat lain di mailbox yang sama.',
                'unchanged' => 'Tidak ada lampiran yang bisa dikompres.',
                default => null,
            },
        ];

        MailAttachmentCompression::query()->updateOrCreate(
            ['mail_business_account_id' => $account->id, 'uid' => $uid],
            $record + ['attempts' => 1],
        );

        if ($result['status'] === 'replaced' && $result['new_uid'] !== null) {
            $this->rememberCopy($account, $uid, $result['new_uid']);
        }
    }

    /**
     * The copy must never be compressed again, and the synced archive row follows the message to its new UID.
     */
    private function rememberCopy(MailAccessAccount $account, int $oldUid, int $newUid): void
    {
        MailAttachmentCompression::query()->updateOrCreate(
            ['mail_business_account_id' => $account->id, 'uid' => $newUid],
            ['status' => MailAttachmentCompression::STATUS_RESULT, 'attempts' => 1, 'note' => "Salinan kompres dari UID {$oldUid}."],
        );

        $archivedMessages = MailBusinessMessage::query()
            ->where('mail_business_account_id', $account->id)
            ->where('folder', MailInboxService::FOLDER_INBOX);

        if ((clone $archivedMessages)->where('uid', $newUid)->exists()) {
            (clone $archivedMessages)->where('uid', $oldUid)->delete();

            return;
        }

        (clone $archivedMessages)->where('uid', $oldUid)->update(['uid' => $newUid]);
    }

    private function formatSize(int $bytes): string
    {
        return number_format($bytes / (1024 * 1024), 1, ',', '.').' MB';
    }
}
