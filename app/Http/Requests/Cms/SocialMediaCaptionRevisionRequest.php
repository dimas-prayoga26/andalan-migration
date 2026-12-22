<?php

namespace App\Http\Requests\Cms;

use App\Services\Claude\CaptionWriter;

/**
 * One caption option with the changes the team wants in it.
 */
class SocialMediaCaptionRevisionRequest extends SocialMediaCaptionRequest
{
    public const MAX_REVISION_LENGTH = 1000;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'caption' => ['required', 'string', 'max:'.CaptionWriter::MAX_CAPTION_LENGTH],
            'revision' => ['required', 'string', 'max:'.self::MAX_REVISION_LENGTH],
            'brief' => ['nullable', 'string', 'max:'.self::MAX_BRIEF_LENGTH],
            ...$this->accountRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'revision.required' => 'Describe what should change first.',
        ];
    }
}
