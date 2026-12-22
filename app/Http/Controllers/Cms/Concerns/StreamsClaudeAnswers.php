<?php

namespace App\Http\Controllers\Cms\Concerns;

use App\Services\Claude\ClaudeException;
use Closure;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Sends the page one JSON object per line: drafts while Claude works, then the answer or a message about what went wrong.
 */
trait StreamsClaudeAnswers
{
    private const SECONDS_BETWEEN_DRAFTS = 0.15;

    /**
     * @param  Closure(Closure(mixed): void): array<string, mixed>  $answer  Gets the function that sends a draft, and returns the last line.
     */
    private function streamAnswer(Closure $answer): StreamedResponse
    {
        return response()->stream(function () use ($answer): void {
            $lastDraftAt = 0.0;
            $sendDraft = function (mixed $draft) use (&$lastDraftAt): void {
                if (microtime(true) - $lastDraftAt >= self::SECONDS_BETWEEN_DRAFTS) {
                    $this->sendLine(['draft' => $draft]);
                    $lastDraftAt = microtime(true);
                }
            };

            try {
                $this->sendLine($answer($sendDraft));
            } catch (ClaudeException $exception) {
                $this->sendLine(['message' => $exception->getMessage()]);
            } catch (Throwable $exception) {
                report($exception);
                $this->sendLine(['message' => 'The request failed. Try again.']);
            }
        }, headers: [
            'Content-Type' => 'application/x-ndjson',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function sendLine(array $line): void
    {
        echo json_encode($line, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";

        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }
}
