<?php

namespace App\Http\Requests\Cms;

use App\Models\SocialMediaAccount;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The brief from which Claude writes the caption options.
 */
class SocialMediaCaptionRequest extends FormRequest
{
    public const MAX_BRIEF_LENGTH = 2000;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->hasAnyPositionPermission(['view-cms']);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'brief' => ['required', 'string', 'max:'.self::MAX_BRIEF_LENGTH],
            ...$this->accountRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'brief.required' => 'Describe what the post is about first.',
            'account_ids.*.exists' => 'Choose only active accounts.',
        ];
    }

    /**
     * The accounts are optional, because a caption can be written before they are chosen.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function accountRules(): array
    {
        return [
            'account_ids' => ['nullable', 'array'],
            'account_ids.*' => [
                'string',
                'distinct',
                Rule::exists((new SocialMediaAccount)->getTable(), 'id')->where('is_active', true),
            ],
        ];
    }
}
