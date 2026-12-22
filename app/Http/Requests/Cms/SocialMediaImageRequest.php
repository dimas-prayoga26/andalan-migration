<?php

namespace App\Http\Requests\Cms;

use App\Services\Claude\CaptionWriter;
use App\Services\Claude\ImageDesigner;
use Illuminate\Validation\Rule;

/**
 * The brief, size and style from which Claude designs one image.
 */
class SocialMediaImageRequest extends SocialMediaCaptionRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'brief' => ['required', 'string', 'max:'.self::MAX_BRIEF_LENGTH],
            'caption' => ['nullable', 'string', 'max:'.CaptionWriter::MAX_CAPTION_LENGTH],
            'format' => $this->formatRule(),
            'style' => ['required', 'string', Rule::in(array_keys(ImageDesigner::STYLES))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'brief.required' => 'Describe what the image is about first.',
        ];
    }

    /**
     * @return array<int, mixed>
     */
    protected function formatRule(): array
    {
        return ['required', 'string', Rule::in(array_keys(ImageDesigner::FORMATS))];
    }
}
