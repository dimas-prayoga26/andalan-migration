<?php

namespace Tests\Feature;

use Anthropic\Client;
use App\Models\User;
use App\Services\Claude\ImageDesigner;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as HttpResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class CmsSocialMediaImageTest extends TestCase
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

    public function test_guests_and_users_without_the_cms_permission_cannot_design_images(): void
    {
        $this->post(route('cms.social-media-posts.images.store'))->assertRedirect(route('login'));
        $this->post(route('cms.social-media-posts.images.revise'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->activeEmployee(['view-settings'])->create());

        $this->postJson(route('cms.social-media-posts.images.store'), $this->imageRequest())->assertForbidden();
        $this->postJson(route('cms.social-media-posts.images.revise'), $this->revisionRequest())->assertForbidden();
        $this->assertSame([], $this->claudeRequests);
    }

    public function test_an_image_is_designed_in_the_chosen_size_and_style(): void
    {
        $this->actingAsCmsUser();
        $this->fakeSvg("<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><rect width='50' height='50' fill='#123456'/></svg>");

        $svg = $this->lastLine($this->postJson(route('cms.social-media-posts.images.store'), $this->imageRequest(['format' => 'portrait', 'caption' => 'Caption terpilih'])))['svg'];

        $this->assertStringContainsString('width="1080" height="1350"', $svg);
        $this->assertStringContainsString('viewBox="0 0 1080 1350"', $svg);
        $this->assertStringContainsString('<rect width="50" height="50" fill="#123456"/>', $svg);

        $this->assertCount(1, $this->claudeRequests);
        $request = $this->claudeRequests[0]['request'];
        $body = json_decode((string) $request->getBody(), true);
        $prompt = $this->lastPrompt();

        $this->assertSame('/v1/messages', $request->getUri()->getPath());
        $this->assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
        $this->assertSame('high', $body['output_config']['effort']);
        $this->assertSame(['svg'], $body['output_config']['format']['schema']['required']);
        $this->assertStringContainsString('Promo karpet', $prompt);
        $this->assertStringContainsString('Caption terpilih', $prompt);
        $this->assertStringContainsString(ImageDesigner::STYLES['poster']['description'], $prompt);
        $this->assertStringContainsString('1080 units wide and 1350 units high', $prompt);
    }

    public function test_one_image_can_be_revised(): void
    {
        $this->actingAsCmsUser();
        $this->fakeSvg("<svg xmlns='http://www.w3.org/2000/svg'><circle r='5'/></svg>");

        $svg = $this->lastLine($this->postJson(route('cms.social-media-posts.images.revise'), $this->revisionRequest()))['svg'];

        $this->assertStringContainsString('<circle r="5"/>', $svg);
        $this->assertStringContainsString('Latar biru', $this->lastPrompt());
        $this->assertStringContainsString('<svg><rect/></svg>', $this->lastPrompt());
    }

    public function test_code_and_links_to_other_files_are_removed_from_the_image(): void
    {
        $this->actingAsCmsUser();
        $this->fakeSvg(<<<'SVG'
            <svg xmlns='http://www.w3.org/2000/svg' xmlns:xlink='http://www.w3.org/1999/xlink' onload='alert(1)'>
                <defs><linearGradient id='g'><stop offset='0' stop-color='#fff'/></linearGradient></defs>
                <style>@import url(https://evil.test/a.css);</style>
                <script>alert(2)</script>
                <foreignObject><div xmlns='http://www.w3.org/1999/xhtml'>html</div></foreignObject>
                <image href='https://evil.test/a.png'/>
                <a href='https://evil.test'><text>link</text></a>
                <rect onclick='alert(3)' fill='url(#g)' width='5'/>
                <rect fill='url(https://evil.test/b.svg#x)' height='6'/>
                <use xlink:href='https://evil.test/c.svg#y' x='7'/>
                <use href='#g' x='8'/>
            </svg>
            SVG);

        $svg = $this->lastLine($this->postJson(route('cms.social-media-posts.images.store'), $this->imageRequest()))['svg'];

        foreach (['evil.test', 'alert', 'script', 'foreignObject', 'onload', 'onclick', '<image', '<a '] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $svg);
        }

        $this->assertStringContainsString('fill="url(#g)"', $svg);
        $this->assertStringContainsString('<use href="#g" x="8"/>', $svg);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableImages(): array
    {
        return [
            'empty' => [''],
            'cut off' => ["<svg xmlns='http://www.w3.org/2000/svg'><rect"],
            'not an image' => ['<html><body>Halo</body></html>'],
            'with a document type' => ["<!DOCTYPE svg [<!ENTITY a 'b'>]><svg xmlns='http://www.w3.org/2000/svg'>&a;</svg>"],
        ];
    }

    #[DataProvider('unusableImages')]
    public function test_an_unusable_image_is_explained(string $svg): void
    {
        $this->actingAsCmsUser();
        $this->fakeSvg($svg);

        $this->assertSame(
            ['message' => 'Claude returned an image that cannot be shown. Try again.'],
            $this->lastLine($this->postJson(route('cms.social-media-posts.images.store'), $this->imageRequest())),
        );
    }

    public function test_incomplete_input_is_rejected_before_claude_is_asked(): void
    {
        $this->actingAsCmsUser();

        $this->postJson(route('cms.social-media-posts.images.store'), ['brief' => '', 'format' => 'poster', 'style' => 'photo'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['brief' => 'Describe what the image is about first.', 'format', 'style']);
        $this->postJson(route('cms.social-media-posts.images.revise'), ['svg' => '', 'revision' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['svg', 'revision' => 'Describe what should change first.', 'format']);
        $this->assertSame([], $this->claudeRequests);
    }

    public function test_a_missing_api_key_is_explained(): void
    {
        $this->actingAsCmsUser();
        config(['services.anthropic.key' => null]);

        $this->assertSame(
            ['message' => 'AI is not configured yet. Fill in ANTHROPIC_API_KEY in the .env file.'],
            $this->lastLine($this->postJson(route('cms.social-media-posts.images.store'), $this->imageRequest())),
        );
        $this->assertSame([], $this->claudeRequests);
    }

    public function test_the_post_form_offers_ai_images(): void
    {
        $this->actingAsCmsUser();
        config(['services.postiz.url' => 'https://postiz.test/api/public/v1', 'services.postiz.key' => 'secret-key']);
        Http::fake(['https://postiz.test/api/public/v1/integrations' => Http::response([])]);

        $this->get(route('cms.social-media-posts.create'))
            ->assertOk()
            ->assertSee('Generate image with AI')
            ->assertSee('Portrait (1080 × 1350)')
            ->assertSee(route('cms.social-media-posts.images.store'), false)
            ->assertSee(route('cms.social-media-posts.images.revise'), false);
    }

    private function actingAsCmsUser(): void
    {
        $this->actingAs(User::factory()->activeEmployee(['view-cms'])->create());
    }

    /**
     * Answer the next Claude requests from this list, so no test ever reaches the real API.
     */
    private function fakeClaude(HttpResponse ...$answers): void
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
     * Claude answers with this SVG, streamed in two pieces.
     */
    private function fakeSvg(string $svg): void
    {
        $text = (string) json_encode(['svg' => $svg]);
        $half = intdiv(strlen($text), 2);
        $events = [
            ['type' => 'message_start', 'message' => [
                'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [],
                'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 1],
            ]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '', 'citations' => null]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => substr($text, 0, $half)]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => substr($text, $half)]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 20]],
            ['type' => 'message_stop'],
        ];

        $this->fakeClaude(new HttpResponse(200, ['Content-Type' => 'text/event-stream'], implode('', array_map(
            fn (array $event): string => "event: {$event['type']}\ndata: ".json_encode($event)."\n\n",
            $events,
        ))));
    }

    private function lastPrompt(): string
    {
        $lastRequest = end($this->claudeRequests);

        return json_decode((string) $lastRequest['request']->getBody(), true)['messages'][0]['content'];
    }

    /**
     * @param  array<string, string>  $changes
     * @return array<string, string>
     */
    private function imageRequest(array $changes = []): array
    {
        return [...['brief' => 'Promo karpet', 'format' => 'square', 'style' => 'poster'], ...$changes];
    }

    /**
     * @return array<string, string>
     */
    private function revisionRequest(): array
    {
        return ['svg' => '<svg><rect/></svg>', 'revision' => 'Latar biru', 'brief' => 'Promo karpet', 'format' => 'square'];
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function lastLine(TestResponse $response): array
    {
        $lines = explode("\n", trim($response->assertOk()->streamedContent()));

        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    }
}
