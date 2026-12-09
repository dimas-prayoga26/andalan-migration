<?php

namespace Tests\Unit;

use App\Services\MailInboxService;
use App\Services\SimpleImapClient;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * Talks to the client through a local socket pair: the test plays the IMAP server with scripted replies.
 */
class SimpleImapClientReplaceTest extends TestCase
{
    /** @var resource */
    private $server;

    private SimpleImapClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        class_exists(MailInboxService::class);
        [$clientEnd, $this->server] = stream_socket_pair(STREAM_PF_INET, STREAM_SOCK_STREAM, STREAM_IPPROTO_TCP);
        $this->client = new SimpleImapClient('localhost', 993, 'ssl', 'recruitment@rnb.co.id', 'secret');
        (new ReflectionProperty($this->client, 'stream'))->setValue($this->client, $clientEnd);
    }

    public function test_message_is_fetched_byte_for_byte_with_its_flags_and_date(): void
    {
        $raw = "Subject: Tes\r\n\r\nBaris terakhir tanpa enter)";
        $this->reply('* 3 FETCH (UID 26 FLAGS (\\Seen \\Recent $Forwarded) INTERNALDATE "09-Dec-2026 08:00:00 +0700" BODY[] {'.strlen($raw)."}\r\n".$raw.")\r\nA0001 OK Fetch completed\r\n");

        $message = $this->client->fetchMessageForRewrite(26);

        $this->assertSame($raw, $message['raw']);
        $this->assertSame(['\\Seen', '$Forwarded'], $message['flags']);
        $this->assertSame('09-Dec-2026 08:00:00 +0700', $message['internal_date']);
    }

    public function test_original_is_removed_only_after_the_copy_is_found(): void
    {
        $this->reply(implode('', [
            "* CAPABILITY IMAP4rev1 UIDPLUS\r\nA0001 OK\r\n",
            "+ Ready for literal data\r\n",
            "A0002 OK [APPENDUID 1 101] Append completed\r\n",
            "* 5 EXISTS\r\nA0003 OK [READ-WRITE] Select completed\r\n",
            "* SEARCH 101\r\nA0004 OK Search completed\r\n",
            "A0005 OK Store completed\r\n",
            "* 2 EXPUNGE\r\nA0006 OK Expunge completed\r\n",
        ]));

        $newUid = $this->client->replaceMessage(26, "Subject: Tes\r\n\r\nisi", ['\\Seen'], '09-Dec-2026 08:00:00 +0700');

        $sent = $this->sentCommands();
        $this->assertSame(101, $newUid);
        $this->assertMatchesRegularExpression('~A0002 APPEND "INBOX" \(\\\\Seen\) "09-Dec-2026 08:00:00 \+0700" \{\d+\}\r\nX-Siap-Copy-Id: ([0-9a-f]{24})\r\nSubject: Tes~', $sent);
        preg_match('~X-Siap-Copy-Id: ([0-9a-f]{24})~', $sent, $marker);
        $this->assertStringContainsString('A0004 UID SEARCH HEADER X-Siap-Copy-Id "'.$marker[1].'"', $sent);
        $this->assertStringContainsString("A0005 UID STORE 26 +FLAGS.SILENT (\\Deleted)\r\nA0006 UID EXPUNGE 26\r\n", $sent);
    }

    public function test_original_stays_when_the_copy_cannot_be_found(): void
    {
        $this->reply(implode('', [
            "* CAPABILITY IMAP4rev1 UIDPLUS\r\nA0001 OK\r\n",
            "+ Ready\r\n",
            "A0002 OK Append completed\r\n",
            "A0003 OK Select completed\r\n",
            "* SEARCH\r\nA0004 OK Search completed\r\n",
        ]));

        try {
            $this->client->replaceMessage(26, "Subject: Tes\r\n\r\nisi", [], null);
            $this->fail('Replacing without a stored copy must fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('email asli tidak dihapus', $exception->getMessage());
        }

        $this->assertStringNotContainsString('EXPUNGE', $this->sentCommands());
    }

    public function test_server_without_uidplus_is_left_untouched(): void
    {
        $this->reply("* CAPABILITY IMAP4rev1\r\nA0001 OK\r\n");

        $this->expectExceptionMessage('UIDPLUS');

        try {
            $this->client->replaceMessage(26, "Subject: Tes\r\n\r\nisi", [], null);
        } finally {
            $this->assertStringNotContainsString('APPEND', $this->sentCommands());
        }
    }

    private function reply(string $data): void
    {
        fwrite($this->server, $data);
    }

    private function sentCommands(): string
    {
        stream_set_blocking($this->server, false);
        $sent = '';

        while (($chunk = fread($this->server, 65536)) !== false && $chunk !== '') {
            $sent .= $chunk;
        }

        return $sent;
    }
}
