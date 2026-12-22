<?php

namespace App\Http\Requests\Cms;

use App\Services\Claude\ImageDesigner;

/**
 * One image option with the changes the team wants in it.
 */
class SocialMediaImageRevisionRequest extends SocialMediaImageRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'svg' => ['required', 'string', 'max:'.ImageDesigner::MAX_SVG_LENGTH],
            'revision' => ['required', 'string', 'max:'.SocialMediaCaptionRevisionRequest::MAX_REVISION_LENGTH],
            'brief' => ['nullable', 'string', 'max:'.self::MAX_BRIEF_LENGTH],
            'format' => $this->formatRule(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'revision.required' => 'Describe what should change first.',
        ];
    }
}
