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
        .hub-card {
            border-radius: 8px;
        }

        .hub-filters {
            display: grid;
            grid-template-columns: repeat(2, minmax(180px, 240px)) auto;
            align-items: center;
            gap: 8px;
            margin-left: auto;
        }

        .hub-header-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .hub-stat {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .hub-stat-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 48px;
            width: 48px;
            height: 48px;
            border-radius: 12px;
            font-size: 20px;
        }

        .hub-stat-value {
            font-size: 28px;
            font-weight: 700;
            line-height: 1.1;
            color: #000;
        }

        .hub-platform-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 40px;
            width: 40px;
            height: 40px;
            border-radius: 10px;
            color: #fff;
            font-size: 18px;
        }

        .hub-platform-instagram { background: linear-gradient(45deg, #f58529, #dd2a7b 50%, #8134af); }
        .hub-platform-facebook { background: #1877f2; }
        .hub-platform-tiktok { background: #000; }
        .hub-platform-youtube { background: #ff0000; }
        .hub-platform-linkedin { background: #0a66c2; }
        .hub-platform-x { background: #000; }
        .hub-platform-threads { background: #000; }
        .hub-platform-other { background: #6c757d; }

        .hub-platform-row + .hub-platform-row {
            margin-top: 18px;
        }

        .hub-platform-row .progress {
            height: 6px;
        }

        .hub-account-card {
            display: flex;
            flex-direction: column;
            height: 100%;
            padding: 16px;
            border: 1px solid #eee;
            border-radius: 8px;
            background: #fff;
        }

        .hub-account-card.is-inactive {
            background: #fafafa;
        }

        .hub-account-card .hub-account-name {
            min-width: 0;
        }

        .hub-account-meta {
            margin-top: 12px;
            color: #6c757d;
            font-size: 13px;
        }

        [data-theme-version="dark"] .hub-account-card {
            border-color: #383838;
            background: transparent;
        }

        [data-theme-version="dark"] .hub-stat-value {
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

        .hub-account-actions {
            display: flex;
            gap: 8px;
            margin-top: auto;
            padding-top: 16px;
        }

        .hub-postiz-states {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
            gap: 12px;
        }

        .hub-postiz-state {
            padding: 12px 14px;
            border: 1px solid #eee;
            border-radius: 8px;
        }

        @media (max-width: 767.98px) {
            .hub-filters {
                grid-template-columns: minmax(0, 1fr);
                width: 100%;
            }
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

@include('partials.swal-alert', ['type' => 'success', 'message' => session('status')])
@include('partials.swal-alert', ['type' => 'error', 'message' => session('error')])

<div class="card hub-card">
    <div class="card-header border-0 flex-wrap gap-3">
        <div>
            <h4 class="card-title mb-1">{{ $pageTitle }}</h4>
            <p class="mb-0 text-muted fs-13">Every company's social media accounts in one place.</p>
        </div>
        <div class="hub-header-actions">
            <a href="{{ route('cms.social-media.index') }}" class="btn light btn-primary btn-sm">
                <i class="fa-solid fa-table-list me-1"></i>Manage Accounts
            </a>
            @include('cms.social-media-hub.partials.connect-button')
        </div>
    </div>
    @if ($companies->isNotEmpty())
        <div class="card-body pt-0">
            <form id="socialMediaHubFilters" method="GET" action="{{ route('cms.social-media-hub.index') }}" class="hub-filters">
                <select name="company" class="form-select" aria-label="Filter by company">
                    <option value="">All companies</option>
                    @foreach ($companies as $company)
                        <option value="{{ $company->id }}" @selected($selectedCompanyId === $company->id)>{{ $company->name }}</option>
                    @endforeach
                </select>
                <select name="platform" class="form-select" aria-label="Filter by platform">
                    <option value="">All platforms</option>
                    @foreach ($platformOptions as $platformKey => $platformOption)
                        <option value="{{ $platformKey }}" @selected($selectedPlatform === $platformKey)>{{ $platformOption['label'] }}</option>
                    @endforeach
                </select>
                @if ($selectedCompanyId || $selectedPlatform)
                    <a href="{{ route('cms.social-media-hub.index') }}" class="btn btn-light btn-sm">Reset</a>
                @endif
            </form>
        </div>
    @endif
</div>

<div class="row">
    @foreach ([
        ['label' => 'Total Accounts', 'value' => $summary['total'], 'icon' => 'fa-solid fa-hashtag', 'tone' => 'primary'],
        ['label' => 'Active', 'value' => $summary['active'], 'icon' => 'fa-solid fa-circle-check', 'tone' => 'success'],
        ['label' => 'Inactive', 'value' => $summary['inactive'], 'icon' => 'fa-solid fa-circle-pause', 'tone' => 'danger'],
        ['label' => 'Companies', 'value' => $summary['companies'], 'icon' => 'fa-solid fa-building', 'tone' => 'warning'],
    ] as $stat)
        <div class="col-sm-6 col-xl-3">
            <div class="card hub-card">
                <div class="card-body hub-stat">
                    <span class="hub-stat-icon bg-{{ $stat['tone'] }} bg-opacity-10 text-{{ $stat['tone'] }}" aria-hidden="true">
                        <i class="{{ $stat['icon'] }}"></i>
                    </span>
                    <div>
                        <div class="hub-stat-value">{{ $stat['value'] }}</div>
                        <div class="text-muted fs-13">{{ $stat['label'] }}</div>
                    </div>
                </div>
            </div>
        </div>
    @endforeach
</div>

<div class="card hub-card">
    <div class="card-header border-0 pb-0 flex-wrap gap-3">
        <div>
            <h4 class="card-title mb-1">Auto Posting ({{ $serviceName }})</h4>
            @if (! $postiz['configured'])
                <p class="mb-0 text-muted fs-13">{{ $serviceName }} is not configured yet. Fill in <code>{{ $requiredSettings[0] }}</code> and <code>{{ $requiredSettings[1] }}</code> in the <code>.env</code> file.</p>
            @elseif ($postiz['error'])
                <p class="mb-0 text-danger fs-13">{{ $postiz['error'] }}</p>
            @else
                <p class="mb-0 text-muted fs-13">
                    <i class="fa-solid fa-circle text-success fs-10 me-1" aria-hidden="true"></i>Connected
                    &middot; {{ $postiz['channelCount'] }} {{ \Illuminate\Support\Str::plural('channel', $postiz['channelCount']) }} in {{ $serviceName }}
                    &middot; {{ $postiz['linkedCount'] }} of {{ $summary['total'] }} accounts linked
                </p>
            @endif
        </div>
        @if ($postiz['configured'] && ! $postiz['error'])
            <div class="hub-header-actions">
                <a href="{{ route('cms.social-media-posts.index') }}" class="btn light btn-primary btn-sm">
                    <i class="fa-solid fa-list me-1"></i>View Posts
                </a>
                <a href="{{ route('cms.social-media-posts.create') }}" class="btn light btn-success btn-sm">
                    <i class="fa-solid fa-paper-plane me-1"></i>Create Post
                </a>
            </div>
        @endif
    </div>
    <div class="card-body">
        @if ($postiz['configured'] && ! $postiz['error'])
            <div class="hub-postiz-states">
                <div class="hub-postiz-state">
                    <div class="hub-stat-value">{{ $postiz['totalPosts'] }}</div>
                    <div class="text-muted fs-13">Made in the CMS this month</div>
                </div>
                @foreach ($postStateOptions as $postState => $postStateOption)
                    <div class="hub-postiz-state">
                        <div class="hub-stat-value">{{ $postiz['stateCounts'][$postState] }}</div>
                        <div class="text-muted fs-13">{{ $postStateOption['label'] }}</div>
                    </div>
                @endforeach
            </div>
        @else
            <p class="mb-0 text-muted fs-13">Once {{ $serviceName }} is connected, accounts linked to a {{ $serviceName }} channel can be posted to and their analytics appear here.</p>
        @endif
    </div>
</div>

@if ($accounts->isEmpty())
    <div class="card hub-card">
        <div class="card-body text-center py-5">
            <i class="fa-solid fa-share-nodes fs-1 text-muted mb-3" aria-hidden="true"></i>
            @if ($selectedCompanyId || $selectedPlatform)
                <h5 class="mb-1">No accounts match these filters.</h5>
                <p class="text-muted mb-0">Choose another company or platform, or reset the filters.</p>
            @else
                <h5 class="mb-1">No social media accounts yet.</h5>
                <p class="text-muted mb-3">Connect the first Facebook Page or Instagram account through Meta to see it here.</p>
                @include('cms.social-media-hub.partials.connect-button')
            @endif
        </div>
    </div>
@else
    <div class="row">
        <div class="col-xl-5">
            <div class="card hub-card">
                <div class="card-header border-0 pb-0">
                    <h4 class="card-title">Accounts per Platform</h4>
                </div>
                <div class="card-body">
                    @foreach ($platformBreakdown as $platformRow)
                        <div class="hub-platform-row">
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <span class="hub-platform-icon hub-platform-{{ $platformRow['key'] }}" aria-hidden="true">
                                    <i class="{{ $platformRow['icon'] }}"></i>
                                </span>
                                <div class="flex-grow-1">
                                    <div class="fw-semibold text-black">{{ $platformRow['label'] }}</div>
                                    <div class="text-muted fs-13">{{ $platformRow['active'] }} active of {{ $platformRow['total'] }}</div>
                                </div>
                                <span class="fw-semibold text-black">{{ $platformRow['share'] }}%</span>
                            </div>
                            <div class="progress" role="progressbar" aria-label="{{ $platformRow['label'] }} share" aria-valuenow="{{ $platformRow['share'] }}" aria-valuemin="0" aria-valuemax="100">
                                <div class="progress-bar bg-primary" style="width: {{ $platformRow['share'] }}%"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="col-xl-7">
            <div class="card hub-card">
                <div class="card-header border-0 pb-0">
                    <h4 class="card-title">Accounts per Company</h4>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered text-nowrap mb-0">
                            <thead>
                                <tr>
                                    <th>Company</th>
                                    @foreach ($usedPlatforms as $platformKey)
                                        <th class="text-center" title="{{ $platformOptions[$platformKey]['label'] }}">
                                            <i class="{{ $platformOptions[$platformKey]['icon'] }}" aria-hidden="true"></i>
                                            <span class="visually-hidden">{{ $platformOptions[$platformKey]['label'] }}</span>
                                        </th>
                                    @endforeach
                                    <th class="text-center">Active</th>
                                    <th class="text-center">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($companyBreakdown as $companyRow)
                                    <tr>
                                        <td class="fw-semibold text-black">{{ $companyRow['name'] }}</td>
                                        @foreach ($usedPlatforms as $platformKey)
                                            <td class="text-center">{{ $companyRow['platforms'][$platformKey] ?? '-' }}</td>
                                        @endforeach
                                        <td class="text-center">{{ $companyRow['active'] }}</td>
                                        <td class="text-center fw-semibold text-black">{{ $companyRow['total'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card hub-card">
        <div class="card-header border-0 pb-0">
            <h4 class="card-title">Account Directory</h4>
        </div>
        <div class="card-body">
            <div class="row g-3">
                @foreach ($accounts as $account)
                    @php
                        $accountPlatform = $platformOptions[$account->platform] ?? $platformOptions['other'];
                    @endphp
                    <div class="col-sm-6 col-xl-4 col-xxl-3">
                        <div class="hub-account-card {{ $account->is_active ? '' : 'is-inactive' }}">
                            <div class="d-flex align-items-start gap-3">
                                <span class="hub-platform-icon hub-platform-{{ array_key_exists($account->platform, $platformOptions) ? $account->platform : 'other' }}" aria-hidden="true">
                                    <i class="{{ $accountPlatform['icon'] }}"></i>
                                </span>
                                <div class="hub-account-name flex-grow-1">
                                    <div class="fw-semibold text-black text-truncate">{{ $account->account_name }}</div>
                                    <div class="text-muted fs-13 text-truncate">
                                        {{ $account->username ? '@'.$account->username : $accountPlatform['label'] }}
                                    </div>
                                </div>
                                <span class="badge badge-sm light {{ $account->is_active ? 'badge-success' : 'badge-danger' }}">
                                    {{ $account->is_active ? 'Active' : 'Inactive' }}
                                </span>
                            </div>
                            <div class="hub-account-meta text-truncate">
                                <i class="fa-solid fa-building me-1" aria-hidden="true"></i>{{ $account->company?->name }}
                            </div>
                            <div class="hub-account-meta">
                                @if ($account->isLinkedToPostiz())
                                    <span class="badge badge-sm light badge-info"><i class="fa-solid fa-link me-1" aria-hidden="true"></i>Connected</span>
                                @else
                                    <span class="badge badge-sm light badge-light">Not connected</span>
                                @endif
                            </div>
                            @include('cms.social-media-hub.partials.account-stats')
                            <div class="hub-account-actions">
                                @if ($account->url)
                                    <a href="{{ $account->url }}" class="btn btn-outline-primary btn-xs" target="_blank" rel="noopener noreferrer">
                                        Open profile<i class="fa-solid fa-arrow-up-right-from-square ms-1" aria-hidden="true"></i>
                                    </a>
                                @endif
                                @if ($account->isLinkedToPostiz() && $postiz['configured'])
                                    <a href="{{ route('cms.social-media-hub.analytics', $account) }}" class="btn btn-outline-success btn-xs">Analytics</a>
                                @elseif (array_key_exists($account->platform, $connectionPlatforms) && $postiz['configured'] && ! $postiz['error'])
                                    <form method="POST" action="{{ route('cms.social-media.connect', $account) }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-primary btn-xs">
                                            <i class="fa-brands fa-meta me-1" aria-hidden="true"></i>Connect to Meta
                                        </button>
                                    </form>
                                @endif
                                <a href="{{ route('cms.social-media.edit', $account) }}" class="btn btn-light btn-xs">Update</a>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
@endif

@include('cms.social-media-hub.partials.connect-modal')
@endsection

@section('script')
    <script>
        (function () {
            var connectModal = document.getElementById('socialMediaConnectModal');

            if (connectModal && connectModal.dataset.openOnLoad === 'true' && window.bootstrap) {
                window.bootstrap.Modal.getOrCreateInstance(connectModal).show();
            }
        })();

        (function () {
            var filterForm = document.getElementById('socialMediaHubFilters');

            if (!filterForm) {
                return;
            }

            filterForm.querySelectorAll('select').forEach(function (select) {
                select.addEventListener('change', function () {
                    filterForm.submit();
                });
            });
        })();
    </script>
    @stack('scripts')
@endsection
