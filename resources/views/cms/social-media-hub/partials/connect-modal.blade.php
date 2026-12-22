@if ($postiz['configured'] && ! $postiz['error'])
    <div
        class="modal fade"
        id="socialMediaConnectModal"
        tabindex="-1"
        aria-labelledby="socialMediaConnectModalTitle"
        aria-hidden="true"
        data-open-on-load="{{ $errors->hasAny(['company_id', 'platform']) ? 'true' : 'false' }}"
    >
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="{{ route('cms.social-media-hub.connections.store') }}" class="modal-content">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="socialMediaConnectModalTitle">Add Social Media</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="socialMediaConnectCompany">Company</label>
                        <select id="socialMediaConnectCompany" name="company_id" class="form-select @error('company_id') is-invalid @enderror" required>
                            <option value="">Choose a company</option>
                            @foreach ($connectionCompanies as $connectionCompany)
                                <option value="{{ $connectionCompany->id }}" @selected(old('company_id') === $connectionCompany->id)>{{ $connectionCompany->name }}</option>
                            @endforeach
                        </select>
                        @error('company_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="socialMediaConnectPlatform">Platform</label>
                        <select id="socialMediaConnectPlatform" name="platform" class="form-select @error('platform') is-invalid @enderror" required>
                            @foreach ($connectionPlatforms as $connectionPlatformKey => $connectionPlatform)
                                <option value="{{ $connectionPlatformKey }}" @selected(old('platform', array_key_first($connectionPlatforms)) === $connectionPlatformKey)>{{ $connectionPlatform['label'] }}</option>
                            @endforeach
                        </select>
                        @error('platform')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <p class="text-muted fs-13 mb-0">
                        <i class="fa-brands fa-meta me-1" aria-hidden="true"></i>You will sign in to Meta and choose the Page or Instagram account. You need to be an admin of it.
                        Afterwards you come back here and the account is ready to post to.
                    </p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="fa-brands fa-meta me-1" aria-hidden="true"></i>Continue to Meta
                    </button>
                </div>
            </form>
        </div>
    </div>
@endif
