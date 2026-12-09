<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\MailAccessAccount;
use App\Models\MailAttachmentCompression;
use App\Models\MailBusinessMessage;
use App\Models\Role;
use App\Models\User;
use App\Services\MailAttachmentCompressor;
use App\Services\MailInboxService;
use App\Support\Mail\MimeAttachmentRewriter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class CompressMailBusinessAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private CompressionFakeMailInboxService $mailInbox;

    private MailAccessAccount $recruitment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mailInbox = new CompressionFakeMailInboxService;
        $this->app->instance(MailInboxService::class, $this->mailInbox);
        $this->app->instance(MailAttachmentCompressor::class, new MailAttachmentCompressor(null, null, false));

        $this->recruitment = MailAccessAccount::query()->create([
            'company_id' => Company::factory()->create()->id,
            'email' => 'recruitment@rnb.co.id',
            'type' => MailAccessAccount::TYPE_APPLICANT_NOTIFICATION,
            'pin' => Hash::make('1234'),
            'is_active' => true,
        ]);
    }

    public function test_large_attachment_is_replaced_by_a_compressed_copy_and_old_links_follow_it(): void
    {
        MailAccessAccount::query()->create([
            'email' => 'dimas@tims.co.id',
            'type' => 'personal',
            'pin' => Hash::make('1234'),
            'is_active' => true,
        ]);
        $this->mailInbox->largeUids = ['recruitment@rnb.co.id' => [26], 'dimas@tims.co.id' => [5]];
        $this->mailInbox->messages[26] = $this->applicantEmail($this->noisePng(2600, 400));
        MailBusinessMessage::query()->forceCreate([
            'mail_business_account_id' => $this->recruitment->id,
            'folder' => MailInboxService::FOLDER_INBOX,
            'uid' => 26,
            'subject' => 'Pengumpulan Technical Test',
        ]);

        $this->artisan('mail-business:compress-attachments')
            ->expectsOutputToContain('recruitment@rnb.co.id UID 26: 1 lampiran')
            ->assertSuccessful();

        $this->assertSame([26], $this->mailInbox->replaceCalls, 'Accounts without a company are never touched.');
        $this->assertDatabaseHas('mail_attachment_compressions', ['uid' => 26, 'status' => MailAttachmentCompression::STATUS_COMPRESSED, 'new_uid' => 101]);
        $this->assertDatabaseHas('mail_attachment_compressions', ['uid' => 101, 'status' => MailAttachmentCompression::STATUS_RESULT]);
        $this->assertDatabaseHas('mail_business_messages', ['mail_business_account_id' => $this->recruitment->id, 'uid' => 101]);
        $this->assertStringContainsString('filename="Technical Test - Kreatif.jpg"', $this->mailInbox->storedCopies[101]);
        $this->assertStringStartsWith(MimeAttachmentRewriter::MARKER_HEADER, $this->mailInbox->storedCopies[101]);
        $this->assertLessThan(strlen($this->mailInbox->messages[26]), strlen($this->mailInbox->storedCopies[101]));

        // The copy shows up as a large message too, but is never compressed again.
        $this->mailInbox->largeUids['recruitment@rnb.co.id'] = [26, 101];
        $this->artisan('mail-business:compress-attachments')->assertSuccessful();
        $this->assertSame([26], $this->mailInbox->replaceCalls);

        $this->actingAsMailUser()
            ->get(route('administration-finance.email.read', ['uid' => 26]))
            ->assertRedirect(route('administration-finance.email.read', ['uid' => 101]));
        $this->actingAsMailUser()
            ->get(route('administration-finance.email.attachment', ['uid' => 26, 'attachment' => 1]))
            ->assertRedirect(route('administration-finance.email.attachment', ['uid' => 101, 'attachment' => 1]));
    }

    public function test_messages_that_cannot_be_compressed_are_recorded_and_failures_are_retried(): void
    {
        $this->mailInbox->largeUids = ['recruitment@rnb.co.id' => [30, 31, 32]];
        $this->mailInbox->notOwned = [30];
        $this->mailInbox->failingUid = 31;
        $this->mailInbox->messages[32] = $this->applicantEmail(random_bytes(1_200_000));

        $this->artisan('mail-business:compress-attachments')->assertSuccessful();

        $this->assertDatabaseHas('mail_attachment_compressions', ['uid' => 30, 'status' => MailAttachmentCompression::STATUS_SKIPPED]);
        $this->assertDatabaseHas('mail_attachment_compressions', ['uid' => 31, 'status' => MailAttachmentCompression::STATUS_FAILED, 'attempts' => 1]);
        $this->assertDatabaseHas('mail_attachment_compressions', ['uid' => 32, 'status' => MailAttachmentCompression::STATUS_SKIPPED, 'note' => 'Tidak ada lampiran yang bisa dikompres.']);

        $this->artisan('mail-business:compress-attachments')->assertSuccessful();

        $this->assertSame([32, 31, 30, 31], $this->mailInbox->replaceCalls);
        $this->assertDatabaseHas('mail_attachment_compressions', ['uid' => 31, 'attempts' => 2]);
    }

    public function test_account_without_inbox_configuration_is_skipped_without_logging_an_error(): void
    {
        MailAccessAccount::query()->create([
            'company_id' => Company::factory()->create()->id,
            'email' => 'recruitment@andalanku.com',
            'type' => MailAccessAccount::TYPE_APPLICANT_NOTIFICATION,
            'pin' => Hash::make('1234'),
            'is_active' => true,
        ]);
        $this->mailInbox->unconfigured = ['recruitment@andalanku.com'];
        $this->mailInbox->largeUids = ['recruitment@andalanku.com' => [7], 'recruitment@rnb.co.id' => []];
        Log::spy();

        $this->artisan('mail-business:compress-attachments')
            ->expectsOutputToContain('recruitment@andalanku.com: dilewati, belum ada konfigurasi inbox.')
            ->assertSuccessful();

        $this->assertSame([], $this->mailInbox->replaceCalls);
        Log::shouldNotHaveReceived('error');
    }

    public function test_dry_run_reports_without_changing_anything(): void
    {
        $this->mailInbox->largeUids = ['recruitment@rnb.co.id' => [26]];
        $this->mailInbox->messages[26] = $this->applicantEmail($this->noisePng(2600, 400));

        $this->artisan('mail-business:compress-attachments --dry-run')
            ->expectsOutputToContain('Simulasi selesai. Email yang akan diganti: 1')
            ->assertSuccessful();

        $this->assertSame([], $this->mailInbox->storedCopies);
        $this->assertDatabaseCount('mail_attachment_compressions', 0);
    }

    public function test_scheduler_runs_the_compression_every_minute_only_when_switched_on(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'mail-business:compress-attachments'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);

        config(['mail_inboxes.compress_attachments' => false]);
        $this->assertFalse($event->filtersPass($this->app));

        config(['mail_inboxes.compress_attachments' => true]);
        $this->assertTrue($event->filtersPass($this->app));
    }

    private function actingAsMailUser(): static
    {
        $user = User::factory()->superAdministrator()->create();
        $user->assignRole(Role::query()->firstOrCreate(['name' => 'Staff', 'guard_name' => 'web']));

        return $this->actingAs($user)->withSession([
            'mail_business_account_id' => $this->recruitment->id,
            'mail_business_account_selected' => true,
        ]);
    }

    private function applicantEmail(string $attachment): string
    {
        return implode("\r\n", [
            'From: Rizki Cahya <rizki@example.test>',
            'To: recruitment@rnb.co.id',
            'Subject: Pengumpulan Technical Test',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="b1"',
            '',
            '--b1',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Terlampir hasil technical test.',
            '--b1',
            'Content-Type: image/png; name="Technical Test - Kreatif.png"',
            'Content-Disposition: attachment; filename="Technical Test - Kreatif.png"',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($attachment), 76, "\r\n")),
            '--b1--',
            '',
        ]);
    }

    private function noisePng(int $width, int $height): string
    {
        mt_srand($width * $height);
        $image = imagecreatetruecolor($width, $height);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}

class CompressionFakeMailInboxService extends MailInboxService
{
    /** @var array<string, list<int>> */
    public array $largeUids = [];

    /** @var array<int, string> */
    public array $messages = [];

    /** @var array<int, string> */
    public array $storedCopies = [];

    /** @var list<int> */
    public array $notOwned = [];

    /** @var list<string> */
    public array $unconfigured = [];

    public ?int $failingUid = null;

    /** @var list<int> */
    public array $replaceCalls = [];

    private int $nextUid = 100;

    public function hasInboxFor(string $email): bool
    {
        return ! in_array($email, $this->unconfigured, true);
    }

    public function largeInboxMessageUids(string $email, int $minBytes): array
    {
        if (! $this->hasInboxFor($email)) {
            throw new RuntimeException('Konfigurasi inbox untuk email ini belum tersedia.');
        }

        return $this->largeUids[$email] ?? [];
    }

    public function replaceInboxMessage(string $email, int $uid, callable $rewrite): array
    {
        $this->replaceCalls[] = $uid;

        if (in_array($uid, $this->notOwned, true)) {
            return ['status' => 'not_owned', 'original_size' => 0, 'new_size' => null, 'new_uid' => null];
        }

        if ($uid === $this->failingUid) {
            throw new RuntimeException('Koneksi IMAP terputus.');
        }

        $rawMessage = $this->messages[$uid];
        $rewritten = $rewrite($rawMessage);

        if ($rewritten === null) {
            return ['status' => 'unchanged', 'original_size' => strlen($rawMessage), 'new_size' => null, 'new_uid' => null];
        }

        $newUid = ++$this->nextUid;
        $this->storedCopies[$newUid] = $rewritten;

        return ['status' => 'replaced', 'original_size' => strlen($rawMessage), 'new_size' => strlen($rewritten), 'new_uid' => $newUid];
    }
}
