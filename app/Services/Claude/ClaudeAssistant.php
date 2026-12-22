<?php

namespace App\Services\Claude;

use Anthropic\Beta\Messages\BetaRawMessageStreamEvent;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\RateLimitException;
use Closure;
use Illuminate\Support\Str;

/**
 * Asks Claude for an answer with fixed fields, through the Claude API.
 */
class ClaudeAssistant
{
    /**
     * Room for the thinking as well as the answer, because both count towards the limit.
     */
    private const MAX_TOKENS = 32000;

    public function isConfigured(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  (Closure(string): void)|null  $onText  Receives the unfinished JSON answer each time Claude adds to it.
     * @return array<string, mixed>
     */
    public function ask(string $instructions, string $prompt, array $properties, ?Closure $onText = null): array
    {
        if (! $this->isConfigured()) {
            throw ClaudeException::notConfigured();
        }

        $schema = [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];

        try {
            return $this->decode(app(Client::class)->beta->messages->createStream(
                maxTokens: self::MAX_TOKENS,
                messages: [['role' => 'user', 'content' => $prompt]],
                model: (string) config('services.anthropic.model'),
                fallbacks: 'default',
                outputConfig: [
                    'effort' => 'high',
                    'format' => ['type' => 'json_schema', 'schema' => $schema],
                ],
                system: $instructions,
                betas: ['server-side-fallback-2026-07-01'],
            ), $onText);
        } catch (AuthenticationException) {
            throw ClaudeException::invalidKey();
        } catch (PaymentRequiredException) {
            throw ClaudeException::outOfCredit();
        } catch (RateLimitException) {
            throw ClaudeException::rateLimited();
        } catch (InternalServerException) {
            throw ClaudeException::busy();
        } catch (BadRequestException $exception) {
            report($exception);

            throw $this->isOutOfCredit($exception) ? ClaudeException::outOfCredit() : ClaudeException::rejected(400);
        } catch (APIStatusException $exception) {
            if ($this->isOverloaded($exception)) {
                throw ClaudeException::busy();
            }

            report($exception);

            throw ClaudeException::rejected((int) $exception->status);
        } catch (APIConnectionException) {
            throw ClaudeException::unreachable();
        }
    }

    /**
     * @param  iterable<BetaRawMessageStreamEvent>  $events
     * @param  (Closure(string): void)|null  $onText
     * @return array<string, mixed>
     */
    private function decode(iterable $events, ?Closure $onText): array
    {
        $text = '';
        $textAfterFallback = '';
        $stopReason = null;

        foreach ($events as $event) {
            if ($event->type === 'content_block_start' && $event->contentBlock->type === 'fallback') {
                $textAfterFallback = '';
            } elseif ($event->type === 'content_block_delta' && $event->delta->type === 'text_delta') {
                $text .= $event->delta->text;
                $textAfterFallback .= $event->delta->text;

                if ($onText !== null) {
                    $onText($text);
                }
            } elseif ($event->type === 'message_delta') {
                $stopReason = $event->delta->stopReason ?? $stopReason;
            }
        }

        if ($stopReason === 'refusal') {
            throw ClaudeException::refused();
        }

        $answer = json_decode($text, true) ?? json_decode($textAfterFallback, true);

        if (! is_array($answer)) {
            throw ClaudeException::unexpectedResponse();
        }

        return $answer;
    }

    /**
     * An empty credit balance comes back as a plain invalid request, so only its message tells it apart.
     */
    private function isOutOfCredit(BadRequestException $exception): bool
    {
        return Str::contains((string) json_encode($exception->body), 'credit balance', ignoreCase: true);
    }

    /**
     * An error halfway through an answer arrives with the HTTP status 200, so only its type tells it apart.
     */
    private function isOverloaded(APIStatusException $exception): bool
    {
        return Str::contains((string) json_encode($exception->body), ['overloaded_error', '"api_error"']);
    }
}
