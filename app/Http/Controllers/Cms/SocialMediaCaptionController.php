<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Cms\Concerns\StreamsClaudeAnswers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cms\SocialMediaCaptionRequest;
use App\Http\Requests\Cms\SocialMediaCaptionRevisionRequest;
use App\Models\SocialMediaAccount;
use App\Services\Claude\CaptionWriter;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Caption options and revisions written by Claude for the Create Post form.
 */
class SocialMediaCaptionController extends Controller
{
    use StreamsClaudeAnswers;

    public function __construct(private readonly CaptionWriter $captionWriter) {}

    public function store(SocialMediaCaptionRequest $request): StreamedResponse
    {
        $accounts = $this->accounts($request);

        return $this->streamAnswer(fn (Closure $sendDraft): array => ['options' => $this->captionWriter->options(
            (string) $request->validated('brief'),
            $accounts,
            $sendDraft,
        )]);
    }

    public function revise(SocialMediaCaptionRevisionRequest $request): StreamedResponse
    {
        $accounts = $this->accounts($request);

        return $this->streamAnswer(fn (Closure $sendDraft): array => ['caption' => $this->captionWriter->revise(
            (string) $request->validated('caption'),
            (string) $request->validated('revision'),
            $request->validated('brief'),
            $accounts,
            $sendDraft,
        )]);
    }

    /**
     * @return EloquentCollection<int, SocialMediaAccount>
     */
    private function accounts(SocialMediaCaptionRequest $request): EloquentCollection
    {
        return SocialMediaAccount::query()
            ->with('company:id,name')
            ->whereIn('id', $request->validated('account_ids') ?? [])
            ->orderBy('account_name')
            ->get();
    }
}
