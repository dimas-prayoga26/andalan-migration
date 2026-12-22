<?php

namespace App\Http\Requests\Cms;

use App\Models\Company;
use App\Models\SocialMediaAccount;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SocialMediaConnectionRequest extends FormRequest
{
    /**
     * Platforms that can be connected through Meta, with the label shown in the CMS and the matching Postiz channel type.
     *
     * @var array<string, array{label: string, integration: string}>
     */
    public const PLATFORMS = [
        SocialMediaAccount::PLATFORM_FACEBOOK => ['label' => 'Facebook Page', 'integration' => 'facebook'],
        SocialMediaAccount::PLATFORM_INSTAGRAM => ['label' => 'Instagram (Business or Creator)', 'integration' => 'instagram'],
    ];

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
            'company_id' => ['required', 'string', Rule::exists((new Company)->getTable(), 'id')->where('is_active', true)],
            'platform' => ['required', 'string', Rule::in(array_keys(self::PLATFORMS))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_id.required' => 'Choose the company that owns the account.',
            'company_id.exists' => 'Choose an active company.',
            'platform.required' => 'Choose a platform.',
            'platform.in' => 'Only Facebook Pages and Instagram accounts can be connected through Meta.',
        ];
    }
}
