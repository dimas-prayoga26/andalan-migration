@extends('layouts.main')

@section('title', 'CMS - '.$pageTitle)
@section('navbarTitle', 'CMS')

@section('css')
    @php
        $dashboardCssPath = public_path('assets/css/dashboard.css');
        $dashboardCssVersion = file_exists($dashboardCssPath) ? filemtime($dashboardCssPath) : time();
    @endphp
    <link rel="stylesheet" href="{{ asset('assets/css/dashboard.css') }}?v={{ $dashboardCssVersion }}">
@endsection

@section('content')
@include('layouts.breadcrumb', [
    'title' => 'CMS',
    'current' => $pageTitle,
    'homeRoute' => 'dashboard',
])
@include('cms.partials.social-media-tabs')

<form method="POST" action="{{ route('cms.social-media-hub.connections.meta.store') }}">
    @csrf
    <div class="card">
        <div class="card-header border-0">
            <div>
                <h4 class="card-title mb-1">{{ $pageTitle }}</h4>
                <p class="mb-0 text-muted fs-13">You allowed several {{ $platform['label'] }} accounts. Choose the one to add now; the others can be added later.</p>
            </div>
        </div>
        <div class="card-body pt-0">
            <div class="list-group">
                @foreach ($accounts as $account)
                    <label class="list-group-item d-flex align-items-center gap-3">
                        <input class="form-check-input m-0" type="radio" name="external_id" value="{{ $account['external_id'] }}" required>
                        <i class="{{ $platform['icon'] }} fs-4" aria-hidden="true"></i>
                        <span>
                            <span class="d-block fw-semibold text-black">{{ $account['name'] }}</span>
                            @if ($account['username'])
                                <span class="d-block text-muted fs-12">{{ '@'.$account['username'] }}</span>
                            @endif
                        </span>
                    </label>
                @endforeach
            </div>
            @error('external_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
        </div>
        <div class="card-footer d-flex justify-content-between">
            <a href="{{ route('cms.social-media-hub.index') }}" class="btn btn-light">Cancel</a>
            <button type="submit" class="btn btn-success">Connect Account</button>
        </div>
    </div>
</form>
@endsection
