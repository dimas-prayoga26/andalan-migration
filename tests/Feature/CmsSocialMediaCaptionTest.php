<?php

namespace Tests\Feature;

use Anthropic\Client;
use App\Http\Requests\Cms\SocialMediaCaptionRequest;
use App\Http\Requests\Cms\SocialMediaCaptionRevisionRequest;
use App\Models\Company;
use App\Models\SocialMediaAccount;
use App\Models\User;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CmsSocialMediaCaptionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Requests the Claude client sent, newest last.
     *
     * @var array<int, array{request: Request}>
     */
    private array $claudeRequests = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Process::preventStrayProcesses();
        config(['services.anthropic.key' => 'test-key', 'services.anthropic.model' => 'claude-opus-5-5']);
        $this->fakeClaude();
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->post(route('cms.social-media-posts.captions.store'))->assertRedirect(route('login'));
        $this->post(route('cms.social-media-posts.captions.revise'))->assertRedirect(route('login'));
    }

    public function test_captions_are_forbidden_without_the_cms_permission(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-settings'])->create());

        $this->postJson(route('cms.social-media-posts.captions.store'), ['brief' => 'Promo'])->assertForbidden();
        $this->postJson(route('cms.social-media-posts.captions.revise'), ['caption' => 'Halo', 'revision' => 'Singkat'])->assertForbidden();
        $this->assertSame([], $this->claudeRequests);
    }

    public function test_a_brief_returns_three_options(): void
    {
        $this->actingAsCmsUser();
        $company = Company::factory()->create(['name' => 'Karpet Merah']);
        $facebook = SocialMediaAccount::factory()->for($company)->create(['platform' => SocialMediaAccount::PLATFORM_FACEBOOK, 'account_name' => 'Karpet FB']);
        $x = SocialMediaAccount::factory()->for($company)->create(['platform' => SocialMediaAccount::PLATFORM_X, 'account_name' => 'Karpet X']);
        $this->fakeClaude($this->claudeAnswer($this->optionsAnswer()));

        $this->assertLastLine(['options' => [
            ['angle' => 'Promo langsung', 'caption' => "Diskon 20%!\nChat kami."],
            ['angle' => 'Cerita', 'caption' => 'Sejuknya karpet baru.'],
            ['angle' => 'Tips', 'caption' => 'Cara memilih karpet.'],
        ]], $this->postJson(route('cms.social-media-posts.captions.store'), [
            'brief' => 'Promo karpet masjid diskon 20%',
            'account_ids' => [$facebook->id, $x->id],
        ]));

        $this->assertCount(1, $this->claudeRequests);
        $request = $this->claudeRequests[0]['request'];
        $body = json_decode((string) $request->getBody(), true);
        $prompt = $body['messages'][0]['content'];

        $this->assertSame('/v1/messages', $request->getUri()->getPath());
        $this->assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $request->getHeaderLine('anthropic-beta'));
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertTrue($body['stream']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertSame('high', $body['output_config']['effort']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertSame(['option_1', 'option_2', 'option_3'], $body['output_config']['format']['schema']['required']);
        $this->assertFalse($body['output_config']['format']['schema']['additionalProperties']);
        $this->assertStringContainsString('Promo karpet masjid diskon 20%', $prompt);
        $this->assertStringContainsString('Karpet FB (Karpet Merah) on Facebook', $prompt);
        $this->assertStringContainsString('under 280 characters', $prompt);
    }

    public function test_options_can_be_written_before_accounts_are_chosen(): void
    {
        $this->actingAsCmsUser();
        $this->fakeClaude($this->claudeAnswer($this->optionsAnswer()));

        $response = $this->postJson(route('cms.social-media-posts.captions.store'), ['brief' => 'Promo']);

        $this->assertCount(3, $this->lines($response)[array_key_last($this->lines($response))]['options']);
        $this->assertStringContainsString('Not chosen yet', $this->lastPrompt());
    }

    public function test_one_option_can_be_revised(): void
    {
        $this->actingAsCmsUser();
        $this->fakeClaude($this->claudeAnswer(['caption' => 'Versi lebih singkat.']));

        $this->assertLastLine(['caption' => 'Versi lebih singkat.'], $this->postJson(route('cms.social-media-posts.captions.revise'), [
            'caption' => 'Caption opsi dua yang panjang.',
            'revision' => 'Lebih singkat',
            'brief' => 'Promo karpet masjid',
        ]));

        $prompt = $this->lastPrompt();
        $this->assertStringContainsString('Caption opsi dua yang panjang.', $prompt);
        $this->assertStringContainsString('Lebih singkat', $prompt);
        $this->assertStringContainsString('Promo karpet masjid', $prompt);
    }

    public function test_the_options_are_shown_while_claude_writes_them(): void
    {
        $this->actingAsCmsUser();
        $this->fakeClaude($this->claudeAnswer(['option_1' => ['angle' => 'Promo', 'caption' => 'Diskon']] + $this->optionsAnswer()));

        $response = $this->postJson(route('cms.social-media-posts.captions.store'), ['brief' => 'Promo']);
        $response->assertHeader('Content-Type', 'application/x-ndjson');

        // The first half of the answer stops after the first option.
        $this->assertSame([
            ['angle' => 'Promo', 'caption' => 'Diskon', 'is_done' => true],
            ['angle' => '', 'caption' => '', 'is_done' => false],
            ['angle' => '', 'caption' => '', 'is_done' => false],
        ], $this->lines($response)[0]['draft']);
    }

    public function test_an_error_halfway_through_the_answer_is_explained(): void
    {
        $this->actingAsCmsUser();
        $this->fakeClaude(new Response(200, ['Content-Type' => 'text/event-stream'], $this->serverSentEvents([
            ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']],
        ])));

        $this->assertLastLine(
            ['message' => 'Claude is busy right now. Try again in a minute.'],
            $this->postJson(route('cms.social-media-posts.captions.store'), ['brief' => 'Promo']),
        );
    }

    public function test_incomplete_input_is_rejected_before_claude_is_asked(): void
    {
        $this->actingAsCmsUser();
        $inactive = SocialMediaAccount::factory()->create(['is_active' => false]);

        $this->postJson(route('cms.social-media-posts.captions.store'), ['brief' => ' '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['brief' => 'Describe what the post is about first.']);
        $this->postJson(route('cms.social-media-posts.captions.store'), [
            'brief' => str_repeat('a', SocialMediaCaptionRequest::MAX_BRIEF_LENGTH + 1),
            'account_ids' => [$inactive->id],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['brief', 'account_ids.0' => 'Choose only active accounts.']);
        $this->postJson(route('cms.social-media-posts.captions.revise'), [
            'caption' => '',
            'revision' => str_repeat('a', SocialMediaCaptionRevisionRequest::MAX_REVISION_LENGTH + 1),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['caption', 'revision']);

        $this->assertSame([], $this->claudeRequests);
    }

    public function test_a_missing_api_key_is_explained(): void
    {
        $this->actingAsCmsUser();
        config(['services.anthropic.key' => null]);

        $this->assertLastLine(['message' => 'AI is not configured yet. Fill in ANTHROPIC_API_KEY in the .env file.'], $this->postJson(route('cms.social-media-posts.captions.store'), ['brief' => 'Promo']));
        $this->assertSame([], $this->claudeRequests);
    }

    /**
     * @return array<string, array{int, string, string, string}>
     */
    public static function claudeErrors(): array
    {
        return [
            'invalid key' => [401, 'authentication_error', 'invalid x-api-key', 'Claude rejected the API key. Check ANTHROPIC_API_KEY.'],
            'no credit' => [400, 'invalid_request_error', 'Your credit balance is too low to access the Anthropic API.', 'The Claude API credit has run out. Check Billing in the Claude Console.'],
            'billing' => [402, 'billing_error', 'Billing problem', 'The Claude API credit has run out. Check Billing in the Claude Console.'],
            'bad request' => [400, 'invalid_request_error', 'Unknown parameter', 'Claude returned an error (HTTP 400).'],
            'unknown model' => [404, 'not_found_error', 'model: claude-x', 'Claude returned an error (HTTP 404).'],
            'rate limit' => [429, 'rate_limit_error', 'Too many requests', 'Claude is receiving too many requests right now. Try again in a minute.'],
            'overloaded' => [529, 'overloaded_error', 'Overloaded', 'Claude is busy right now. Try again in a minute.'],
        ];
    }

    #[DataProvider('claudeErrors')]
    public function test_claude_errors_are_explained_without_their_details(int $status, string $type, string $claudeMessage, string $expectedMessage): void
    {
        Exceptions::fake();
        $this->actingAsCmsUser();
        $this->fakeClaude(new Response($status, ['Content-Type' => 'application/json'], (string) json_encode([
            'type' => 'error',
            'error' => ['type' => $type, 'message' => $claudeMessage],
        ])));

        $this->assertLastLine(['message' => $expectedMessage], $this->postJson(route('cms.social-media-posts.captions.store'), ['brief' => 'Promo']));
    }

    public function test_an_unreachable_claude_is_explained(): void
    {
        $this->actingAsCmsUser();
        $this->fakeClaude(new ConnectException('Timed out', new Request('POST', 'https://api.anthropic.com/v1/messages')));

        $this->assertLastLine(['message' => 'Claude could not be reached or took too long to answer. Try again.'], $this->postJson(route('cms.social-media-posts.captions.store'), ['brief' => 'Promo']));
    }

    public function test_a_refusal_and_an_unreadable_answer_are_explained(): void
    {
        $this->actingAsCmsUser();
        $this->fakeClaude(
            $this->claudeAnswer(null, 'refusal'),
            $this->claudeAnswer('{"option_1": {"angle": "Promo', 'max_tokens'),
            $this->claudeAnswer(['option_1' => ['angle' => 'Promo', 'caption' => '']]),
        );

        $this->assertLastLine(['message' => 'Claude could not make this one. Change the wording and try again.'], $this->postJson(route('cms.social-media-posts.captions.store'), ['brief' => 'Promo']));

        foreach (range(1, 2) as $attempt) {
            $this->assertLastLine(['message' => 'Claude returned an answer the CMS could not read. Try again.'], $this->postJson(route('cms.social-media-posts.captions.store'), ['brief' => 'Promo']));
        }
    }

    public function test_requests_are_limited_per_minute(): void
    {
        $this->actingAsCmsUser();

        foreach (range(1, 20) as $attempt) {
            $this->postJson(route('cms.social-media-posts.captions.store'), [])->assertUnprocessable();
        }

        $this->postJson(route('cms.social-media-posts.captions.store'), [])->assertTooManyRequests();
    }

    public function test_the_post_form_offers_ai_captions(): void
    {
        $this->actingAsCmsUser();
        config(['services.postiz.url' => 'https://postiz.test/api/public/v1', 'services.postiz.key' => 'secret-key']);
        Http::fake(['https://postiz.test/api/public/v1/integrations' => Http::response([])]);

        $this->get(route('cms.social-media-posts.create'))
            ->assertOk()
            ->assertSee('Generate with AI')
            ->assertSee(route('cms.social-media-posts.captions.store'), false)
            ->assertSee(route('cms.social-media-posts.captions.revise'), false)
            ->assertDontSee('AI is not configured yet.');

        config(['services.anthropic.key' => null]);

        $this->get(route('cms.social-media-posts.create'))
            ->assertOk()
            ->assertSee('AI is not configured yet. Fill in ANTHROPIC_API_KEY in the .env file.');
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function requestsFromOtherComputers(): array
    {
        return [
            'another computer on the network' => [['REMOTE_ADDR' => '192.168.1.20']],
            'a visitor through a tunnel' => [['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7']],
        ];
    }

    /**
     * @param  array<string, string>  $server
     */
    #[DataProvider('requestsFromOtherComputers')]
    public function test_the_api_key_works_from_any_computer(array $server): void
    {
        $this->actingAsCmsUser();
        $this->fakeClaude($this->claudeAnswer($this->optionsAnswer()));

        $lines = $this->lines($this->withServerVariables($server)->postJson(route('cms.social-media-posts.captions.store'), ['brief' => 'Promo']));

        $this->assertCount(3, end($lines)['options']);
        $this->assertCount(1, $this->claudeRequests);
    }

    private function actingAsCmsUser(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-cms'])->create());
    }

    /**
     * Answer the next Claude requests from this list, so no test ever reaches the real API.
     */
    private function fakeClaude(Response|ConnectException ...$answers): void
    {
        $this->claudeRequests = [];
        $handler = HandlerStack::create(new MockHandler(array_values($answers)));
        $handler->push(Middleware::history($this->claudeRequests));

        $this->app->instance(Client::class, new Client(
            apiKey: 'test-key',
            baseUrl: 'https://api.anthropic.com',
            requestOptions: ['transporter' => new HttpClient(['handler' => $handler]), 'maxRetries' => 0],
        ));
    }

    /**
     * @param  array<string, mixed>|string|null  $answer
     */
    private function claudeAnswer(array|string|null $answer, string $stopReason = 'end_turn'): Response
    {
        $text = is_array($answer) ? (string) json_encode($answer) : (string) $answer;
        $firstPiece = Str::before($text, '"option_2"');
        $events = [
            ['type' => 'message_start', 'message' => [
                'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [],
                'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 1],
            ]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '', 'citations' => null]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $firstPiece]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => Str::after($text, $firstPiece)]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null], 'usage' => ['output_tokens' => 20]],
            ['type' => 'message_stop'],
        ];

        return new Response(200, ['Content-Type' => 'text/event-stream'], $this->serverSentEvents($events));
    }

    /**
     * @param  list<array<string, mixed>>  $events
     */
    private function serverSentEvents(array $events): string
    {
        return implode('', array_map(fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n", $events));
    }

    /**
     * Every line of a streamed answer: drafts first, then the result or an error message.
     *
     * @param  TestResponse<\Symfony\Component\HttpFoundation\Response>  $response
     * @return list<array<string, mixed>>
     */
    private function lines(TestResponse $response): array
    {
        return array_map(
            fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", trim($response->assertOk()->streamedContent())),
        );
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  TestResponse<\Symfony\Component\HttpFoundation\Response>  $response
     */
    private function assertLastLine(array $expected, TestResponse $response): void
    {
        $lines = $this->lines($response);

        $this->assertSame($expected, end($lines));
    }

    /**
     * @return array<string, array{angle: string, caption: string}>
     */
    private function optionsAnswer(): array
    {
        return [
            'option_1' => ['angle' => 'Promo langsung', 'caption' => "Diskon 20%!\nChat kami.\n"],
            'option_2' => ['angle' => 'Cerita', 'caption' => 'Sejuknya karpet baru.'],
            'option_3' => ['angle' => 'Tips', 'caption' => 'Cara memilih karpet.'],
        ];
    }

    private function lastPrompt(): string
    {
        $lastRequest = end($this->claudeRequests);

        return json_decode((string) $lastRequest['request']->getBody(), true)['messages'][0]['content'];
    }
}
