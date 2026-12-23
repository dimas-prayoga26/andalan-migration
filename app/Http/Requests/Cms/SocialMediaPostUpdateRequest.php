<?php

namespace App\Http\Requests\Cms;

use App\Models\User;
use App\Services\Postiz\PostizPostPayload;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SocialMediaPostUpdateRequest extends FormRequest
{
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
            'content' => ['required', 'string', 'max:5000'],
            'type' => ['required', 'string', Rule::in([PostizPostPayload::TYPE_NOW, PostizPostPayload::TYPE_SCHEDULE, PostizPostPayload::TYPE_DRAFT])],
            'scheduled_at' => ['exclude_if:type,'.PostizPostPayload::TYPE_NOW, 'nullable', 'required_if:type,'.PostizPostPayload::TYPE_SCHEDULE, 'date', 'after:now'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'content.required' => 'Write a caption.',
            'scheduled_at.required_if' => 'Choose when the post should be published.',
            'scheduled_at.after' => 'The schedule must be in the future.',
        ];
    }
}
