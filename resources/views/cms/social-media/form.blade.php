@extends('layouts.main')

@section('title', 'CMS - '.$pageTitle)
@section('navbarTitle', 'CMS')

@section('css')
    @php
        $dashboardCssPath = public_path('assets/css/dashboard.css');
        $dashboardCssVersion = file_exists($dashboardCssPath) ? filemtime($dashboardCssPath) : time();
    @endphp
    <link rel="stylesheet" href="{{ asset('assets/css/dashboard.css') }}?v={{ $dashboardCssVersion }}">
    <style>
        .cms-form-card {
            border-radius: 8px;
        }
    </style>
@endsection

@section('content')
@php
    $isEdit = $mode === 'edit';
@endphp

@include('layouts.breadcrumb', [
    'title' => 'CMS',
    'current' => $pageTitle,
    'homeRoute' => 'dashboard',
])
@include('cms.partials.social-media-tabs')

<form method="POST" action="{{ $isEdit ? route('cms.social-media.update', ['socialMediaAccount' => $socialMediaAccount]) : route('cms.social-media.store') }}">
    @csrf
    @if ($isEdit)
        @method('PUT')
    @endif

    <div class="card cms-form-card">
        <div class="card-header border-0">
            <div>
                <h4 class="card-title mb-1">{{ $pageTitle }}</h4>
                <p class="mb-0 text-muted fs-13">Manage company, platform, profile link, and active status. Do not store passwords here.</p>
            </div>
        </div>
        <div class="card-body">
            @if ($errors->any())
                @include('partials.swal-alert', [
                    'type' => 'error',
                    'title' => 'The data is not valid.',
                    'message' => 'Please check the required fields again.',
                ])
            @endif

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="socialMediaCompany">Company</label>
                    <select id="socialMediaCompany" name="company_id" class="form-select @error('company_id') is-invalid @enderror" required>
                        <option value="">Select company</option>
                        @foreach ($companies as $company)
                            <option value="{{ $company->id }}" @selected(old('company_id', $socialMediaAccount?->company_id) === $company->id)>{{ $company->name }}</option>
                        @endforeach
                    </select>
                    @error('company_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="socialMediaPlatform">Platform</label>
                    <select id="socialMediaPlatform" name="platform" class="form-select @error('platform') is-invalid @enderror" required>
                        <option value="">Select platform</option>
                        @foreach ($platformOptions as $platformValue => $platform)
                            <option value="{{ $platformValue }}" @selected(old('platform', $socialMediaAccount?->platform) === $platformValue)>{{ $platform['label'] }}</option>
                        @endforeach
                    </select>
                    @error('platform')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="socialMediaAccountName">Account Name</label>
                    <input type="text" id="socialMediaAccountName" name="account_name" class="form-control @error('account_name') is-invalid @enderror" value="{{ old('account_name', $socialMediaAccount?->account_name) }}" maxlength="255" required>
                    @error('account_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="socialMediaUsername">Username</label>
                    <input type="text" id="socialMediaUsername" name="username" class="form-control @error('username') is-invalid @enderror" value="{{ old('username', $socialMediaAccount?->username) }}" maxlength="255" autocomplete="off">
                    @error('username')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    <label class="form-label" for="socialMediaUrl">Profile Link <span class="text-muted fs-13">(optional)</span></label>
                    <input type="url" id="socialMediaUrl" name="url" class="form-control @error('url') is-invalid @enderror" value="{{ old('url', $socialMediaAccount?->url) }}" maxlength="255" placeholder="https://">
                    @error('url')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    <label class="form-label" for="socialMediaPostizChannel">{{ $serviceName }} Channel</label>
                    @if (! $postizConfigured)
                        <p class="form-control-plaintext text-muted fs-13 py-0 mb-0">{{ $serviceName }} is not configured yet, so this account cannot be linked for auto posting.</p>
                    @elseif ($postizError)
                        <p class="form-control-plaintext text-danger fs-13 py-0 mb-0">{{ $postizError }} The current link is kept.</p>
                    @else
                        @php
                            $selectedPostizChannel = old('postiz_integration_id', $socialMediaAccount?->postiz_integration_id);
                            $knownPostizChannelIds = array_column($postizChannels, 'id');
                        @endphp
                        <select id="socialMediaPostizChannel" name="postiz_integration_id" class="form-select @error('postiz_integration_id') is-invalid @enderror">
                            <option value="">Not linked</option>
                            @foreach ($postizChannels as $postizChannel)
                                <option value="{{ $postizChannel['id'] }}" @selected($selectedPostizChannel === $postizChannel['id'])>
                                    {{ $postizChannel['name'] }} ({{ $postizChannel['identifier'] }}){{ $postizChannel['disabled'] ? ' - disabled in '.$serviceName : '' }}
                                </option>
                            @endforeach
                            @if (filled($selectedPostizChannel) && ! in_array($selectedPostizChannel, $knownPostizChannelIds, true))
                                <option value="{{ $selectedPostizChannel }}" selected>{{ $selectedPostizChannel }} (no longer in {{ $serviceName }})</option>
                            @endif
                        </select>
                        <div class="form-text">{{ $serviceName === 'Postiz' ? 'Connect the account in Postiz first, then choose its channel here to post from the CMS.' : 'Connect to Meta from the Accounts tab fills this in by itself.' }}</div>
                        @error('postiz_integration_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    @endif
                </div>
                <div class="col-12">
                    <label class="form-label" for="socialMediaNotes">Notes</label>
                    <textarea id="socialMediaNotes" name="notes" class="form-control @error('notes') is-invalid @enderror" rows="3" maxlength="2000">{{ old('notes', $socialMediaAccount?->notes) }}</textarea>
                    @error('notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3">
                    <label class="form-label d-block" for="socialMediaIsActive">Status</label>
                    <input type="hidden" name="is_active" value="0">
                    <div class="form-check form-switch mt-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="socialMediaIsActive" name="is_active" value="1" @checked((bool) old('is_active', $socialMediaAccount?->is_active ?? true))>
                        <label class="form-check-label fw-semibold" for="socialMediaIsActive">Active Account</label>
                    </div>
                    @error('is_active')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
            </div>
        </div>
        <div class="card-footer d-flex justify-content-between">
            <a href="{{ route('cms.social-media.index') }}" class="btn btn-light">Close</a>
            <button type="submit" class="btn btn-success">
                <i class="fa-regular fa-floppy-disk me-1"></i>{{ $isEdit ? 'Update' : 'Add' }} Social Media
            </button>
        </div>
    </div>
</form>
@endsection
