<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Http\Requests\Cms\SocialMediaAccountRequest;
use App\Http\Requests\Cms\SocialMediaConnectionRequest;
use App\Models\Company;
use App\Models\SocialMediaAccount;
use App\Services\SocialMedia\SocialMediaException;
use App\Services\SocialMedia\SocialMediaGateway;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class SocialMediaController extends Controller
{
    public function __construct(private readonly SocialMediaGateway $gateway) {}

    public function index(): View
    {
        return view('cms.social-media.index', [
            'pageTitle' => 'Social Media',
            'platformOptions' => SocialMediaAccount::platformOptions(),
            'serviceName' => $this->gateway->name(),
            'metaPlatforms' => array_keys(SocialMediaConnectionRequest::PLATFORMS),
        ]);
    }

    public function datatable(): JsonResponse
    {
        $query = SocialMediaAccount::query()
            ->select('social_media_accounts.*')
            ->with(['company:id,name', 'channel.latestStat']);

        return DataTables::eloquent($query)
            ->editColumn('username', fn (SocialMediaAccount $socialMediaAccount): string => $socialMediaAccount->username ?: '-')
            ->addColumn('stats', fn (SocialMediaAccount $socialMediaAccount): ?array => $socialMediaAccount->channel?->latestStat?->only(['followers', 'following', 'posts']))
            ->removeColumn('channel')
            ->toJson();
    }

    public function create(): View
    {
        return view('cms.social-media.form', [
            'socialMediaAccount' => null,
            'mode' => 'create',
            'pageTitle' => 'Add Social Media',
            'companies' => $this->companies(),
            'platformOptions' => SocialMediaAccount::platformOptions(),
            ...$this->postizChannelOptions(),
        ]);
    }

    public function store(SocialMediaAccountRequest $request): RedirectResponse
    {
        SocialMediaAccount::query()->create($request->validated());

        return redirect()
            ->route('cms.social-media.index')
            ->with('status', 'Social media account has been added.');
    }

    public function edit(SocialMediaAccount $socialMediaAccount): View
    {
        return view('cms.social-media.form', [
            'socialMediaAccount' => $socialMediaAccount,
            'mode' => 'edit',
            'pageTitle' => 'Update Social Media',
            'companies' => $this->companies($socialMediaAccount),
            'platformOptions' => SocialMediaAccount::platformOptions(),
            ...$this->postizChannelOptions(),
        ]);
    }

    public function update(SocialMediaAccountRequest $request, SocialMediaAccount $socialMediaAccount): RedirectResponse
    {
        $socialMediaAccount->update($request->validated());

        return redirect()
            ->route('cms.social-media.index')
            ->with('status', 'Social media account has been updated.');
    }

    /**
     * Delete the account and disconnect its Postiz channel, so the same account can be connected through Meta again later.
     * The account stays when the channel cannot be disconnected, so no channel is left behind without an account.
     */
    public function destroy(Request $request, SocialMediaAccount $socialMediaAccount): JsonResponse|RedirectResponse
    {
        $redirect = redirect()->route('cms.social-media.index');
        $isLinkedToPostiz = $socialMediaAccount->isLinkedToPostiz();

        if ($isLinkedToPostiz) {
            try {
                $this->disconnectPostizChannel((string) $socialMediaAccount->postiz_integration_id);
            } catch (SocialMediaException $exception) {
                return $this->tableActionResponse($request, $redirect, 'The account was not deleted because it could not be disconnected from '.$this->gateway->name().'. '.$exception->getMessage(), false);
            }
        }

        $socialMediaAccount->delete();

        return $this->tableActionResponse($request, $redirect, $isLinkedToPostiz
            ? 'Social media account has been deleted and disconnected from '.$this->gateway->name().'.'
            : 'Social media account has been deleted.');
    }

    /**
     * Disconnect the account from Postiz but keep it in the CMS, so it can be connected through Meta again later.
     */
    public function disconnect(Request $request, SocialMediaAccount $socialMediaAccount): JsonResponse|RedirectResponse
    {
        $redirect = redirect()->route('cms.social-media.index');

        if (! $socialMediaAccount->isLinkedToPostiz()) {
            return $this->tableActionResponse($request, $redirect, 'This account is not connected.', false);
        }

        try {
            $this->disconnectPostizChannel((string) $socialMediaAccount->postiz_integration_id);
        } catch (SocialMediaException $exception) {
            return $this->tableActionResponse($request, $redirect, 'The account could not be disconnected from '.$this->gateway->name().'. '.$exception->getMessage(), false);
        }

        $socialMediaAccount->update(['postiz_integration_id' => null]);

        return $this->tableActionResponse(
            $request,
            $redirect,
            $socialMediaAccount->account_name.' has been disconnected. It stays here, so you can connect it again with Connect to Meta.',
        );
    }

    /**
     * Disconnect the channel, unless Postiz no longer has it.
     */
    private function disconnectPostizChannel(string $integrationId): void
    {
        if (in_array($integrationId, array_column($this->gateway->integrations(), 'id'), true)) {
            $this->gateway->deleteIntegration($integrationId);
        }
    }

    /**
     * Postiz channels for the link select, or why they could not be loaded. Without channels the form leaves the link unchanged.
     *
     * @return array{serviceName: string, postizConfigured: bool, postizChannels: list<array{id: string, name: string, identifier: string, picture: ?string, profile: ?string, disabled: bool}>, postizError: ?string}
     */
    private function postizChannelOptions(): array
    {
        $serviceName = $this->gateway->name();

        if (! $this->gateway->isConfigured()) {
            return ['serviceName' => $serviceName, 'postizConfigured' => false, 'postizChannels' => [], 'postizError' => null];
        }

        try {
            return ['serviceName' => $serviceName, 'postizConfigured' => true, 'postizChannels' => $this->gateway->integrations(), 'postizError' => null];
        } catch (SocialMediaException $exception) {
            return ['serviceName' => $serviceName, 'postizConfigured' => true, 'postizChannels' => [], 'postizError' => $exception->getMessage()];
        }
    }

    /**
     * Active companies, plus the account's current company so an inactive owner stays selected on edit.
     *
     * @return Collection<int, Company>
     */
    private function companies(?SocialMediaAccount $socialMediaAccount = null): Collection
    {
        return Company::query()
            ->where('is_active', true)
            ->when($socialMediaAccount, fn ($query) => $query->orWhere('id', $socialMediaAccount->company_id))
            ->orderBy('name')
            ->get(['id', 'name']);
    }
}
