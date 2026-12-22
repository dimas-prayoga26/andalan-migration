<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Cms\Concerns\StreamsClaudeAnswers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cms\SocialMediaImageRequest;
use App\Http\Requests\Cms\SocialMediaImageRevisionRequest;
use App\Services\Claude\ImageDesigner;
use Closure;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Images and revisions designed by Claude for the Create Post form.
 */
class SocialMediaImageController extends Controller
{
    use StreamsClaudeAnswers;

    public function __construct(private readonly ImageDesigner $imageDesigner) {}

    public function store(SocialMediaImageRequest $request): StreamedResponse
    {
        return $this->streamAnswer(fn (Closure $sendDraft): array => ['svg' => $this->imageDesigner->design(
            (string) $request->validated('brief'),
            $request->validated('caption'),
            (string) $request->validated('format'),
            (string) $request->validated('style'),
            $sendDraft,
        )]);
    }

    public function revise(SocialMediaImageRevisionRequest $request): StreamedResponse
    {
        return $this->streamAnswer(fn (Closure $sendDraft): array => ['svg' => $this->imageDesigner->revise(
            (string) $request->validated('svg'),
            (string) $request->validated('revision'),
            $request->validated('brief'),
            (string) $request->validated('format'),
            $sendDraft,
        )]);
    }
}
