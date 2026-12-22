<?php

namespace App\Http\Requests\Cms;

use App\Models\SocialMediaAccount;
use App\Models\User;
use App\Services\Postiz\PostizPostPayload;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SocialMediaPostRequest extends FormRequest
{
    public const MAX_MEDIA_FILES = 10;

    /**
     * Largest upload in kilobytes, matching the 50 MB body limit of Postiz.
     */
    public const MAX_MEDIA_KILOBYTES = 51200;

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
            'account_ids' => ['required', 'array', 'min:1'],
            'account_ids.*' => [
                'required',
                'string',
                'distinct',
                Rule::exists((new SocialMediaAccount)->getTable(), 'id')
                    ->where('is_active', true)
                    ->whereNotNull('postiz_integration_id'),
            ],
            'content' => ['required', 'string', 'max:5000'],
            'type' => ['required', 'string', Rule::in([PostizPostPayload::TYPE_NOW, PostizPostPayload::TYPE_SCHEDULE, PostizPostPayload::TYPE_DRAFT])],
            'scheduled_at' => ['exclude_if:type,'.PostizPostPayload::TYPE_NOW, 'nullable', 'required_if:type,'.PostizPostPayload::TYPE_SCHEDULE, 'date', 'after:now'],
            'media' => ['nullable', 'array', 'max:'.self::MAX_MEDIA_FILES],
            'media.*' => ['file', 'mimetypes:image/jpeg,image/png,image/gif,image/webp,video/mp4', 'max:'.self::MAX_MEDIA_KILOBYTES],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'account_ids.required' => 'Choose at least one account.',
            'account_ids.*.exists' => 'Only active accounts linked to a Postiz channel can be posted to.',
            'scheduled_at.required_if' => 'Choose when the post should be published.',
            'scheduled_at.after' => 'The schedule must be in the future.',
            'media.*.mimetypes' => 'Media must be a JPG, PNG, GIF or WEBP image, or an MP4 video.',
            'media.*.max' => 'Each media file may be at most 50 MB.',
        ];
    }
}
