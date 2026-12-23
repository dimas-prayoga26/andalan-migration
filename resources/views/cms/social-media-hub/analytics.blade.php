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
        .analytics-card {
            border-radius: 8px;
        }

        .analytics-metric {
            height: 100%;
            padding: 16px;
            border: 1px solid #eee;
            border-radius: 8px;
            background: #fff;
        }

        .analytics-metric-value {
            font-size: 28px;
            font-weight: 700;
            line-height: 1.1;
            color: #000;
        }
        [data-theme-version="dark"] .analytics-metric {
            border-color: #383838;
            background: transparent;
        }

        [data-theme-version="dark"] .analytics-metric-value {
            color: #fff;
        }

        .social-account-stats {
            display: flex;
            flex-wrap: wrap;
            gap: 4px 24px;
            margin: 12px 0 0;
        }

        .social-account-stats dt {
            color: #6c757d;
            font-size: 12px;
            font-weight: 400;
        }

        .social-account-stats dd {
            margin: 0;
            color: #000;
            font-size: 18px;
            font-weight: 700;
            line-height: 1.2;
        }

        [data-theme-version="dark"] .social-account-stats dd {
            color: #fff;
        }

    </style>
@endsection

@section('content')
@include('layouts.breadcrumb', [
    'title' => 'CMS',
    'current' => $pageTitle,
    'homeRoute' => 'dashboard',
])
@include('cms.partials.social-media-tabs')

<div class="card analytics-card">
    <div class="card-header border-0 flex-wrap gap-3">
        <div class="d-flex align-items-center gap-3">
            <i class="{{ $platformOptions[$account->platform]['icon'] ?? 'fa-solid fa-globe' }} fs-2" aria-hidden="true"></i>
            <div>
                <h4 class="card-title mb-1">{{ $account->account_name }}</h4>
                <p class="mb-0 text-muted fs-13">
                    {{ $account->company?->name }}
                    @if ($account->username)
                        &middot; {{ '@'.$account->username }}
                    @endif
                </p>
                @include('cms.social-media-hub.partials.account-stats')
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <div class="btn-group" role="group" aria-label="Period">
                @foreach ($periods as $period)
                    <a
                        href="{{ route('cms.social-media-hub.analytics', ['socialMediaAccount' => $account, 'days' => $period]) }}"
                        class="btn btn-sm {{ $days === $period ? 'btn-primary' : 'btn-outline-primary' }}"
                        @if ($days === $period) aria-current="page" @endif
                    >{{ $period }} days</a>
                @endforeach
            </div>
            <a href="{{ route('cms.social-media-hub.index') }}" class="btn btn-light btn-sm">Back to Hub</a>
        </div>
    </div>
    <div class="card-body pt-0">
        @if ($postizError)
            <div class="alert alert-danger mb-0">{{ $postizError }}</div>
        @elseif ($metrics === [])
            <div class="alert alert-info mb-0">{{ $serviceName }} has no statistics for this account in the last {{ $days }} days.</div>
        @else
            <p class="text-muted fs-13">Statistics from {{ $serviceName }} for the last {{ $days }} days.</p>
            <div class="row g-3">
                @foreach ($metrics as $metric)
                    <div class="col-sm-6 col-xl-3">
                        <div class="analytics-metric">
                            <div class="text-muted fs-13 mb-1">{{ $metric['label'] }}</div>
                            <div class="analytics-metric-value">
                                {{ \App\Services\Postiz\PostizClient::formatMetric($metric['value']) }}
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>

@includeWhen($hasCharts, 'cms.social-media-hub.partials.analytics-charts')
@endsection

@section('script')
    @stack('scripts')
@endsection
