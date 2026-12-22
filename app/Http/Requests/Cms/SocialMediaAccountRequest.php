<?php

namespace App\Http\Requests\Cms;

use App\Models\Company;
use App\Models\SocialMediaAccount;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SocialMediaAccountRequest extends FormRequest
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
            'company_id' => ['required', 'string', Rule::exists((new Company)->getTable(), 'id')],
            'platform' => ['required', 'string', Rule::in(array_keys(SocialMediaAccount::platformOptions()))],
            'account_name' => ['required', 'string', 'max:255'],
            'username' => ['nullable', 'string', 'max:255'],
            'url' => [
                'nullable',
                'string',
                'url:http,https',
                'max:255',
                Rule::unique((new SocialMediaAccount)->getTable(), 'url')->ignore($this->route('socialMediaAccount')),
            ],
            'postiz_integration_id' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique((new SocialMediaAccount)->getTable(), 'postiz_integration_id')->ignore($this->route('socialMediaAccount')),
            ],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'url.url' => 'The profile link must be a full URL starting with http:// or https://.',
            'url.unique' => 'This profile link is already registered.',
            'postiz_integration_id.unique' => 'This Postiz channel is already linked to another account.',
        ];
    }

    /**
     * Store the username without the leading "@" so it is consistent however it was typed.
     */
    protected function prepareForValidation(): void
    {
        $username = $this->input('username');

        if (is_string($username)) {
            $this->merge(['username' => ltrim($username, '@') ?: null]);
        }
    }
}
