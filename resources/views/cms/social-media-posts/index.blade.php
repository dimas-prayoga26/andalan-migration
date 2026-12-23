@extends('layouts.main')

@section('title', 'CMS - '.$pageTitle)
@section('navbarTitle', 'CMS')

@section('css')
    @php
        $dashboardCssPath = public_path('assets/css/dashboard.css');
        $dashboardCssVersion = file_exists($dashboardCssPath) ? filemtime($dashboardCssPath) : time();
    @endphp
    <link rel="stylesheet" href="{{ asset('assets/css/dashboard.css') }}?v={{ $dashboardCssVersion }}">
    <link rel="stylesheet" href="{{ asset('assets/vendor/sweetalert2/sweetalert2.min.css') }}">
    <style>
        .posts-card {
            border-radius: 8px;
        }

        .posts-filters {
            display: grid;
            grid-template-columns: minmax(160px, 200px) minmax(180px, 260px) minmax(160px, 200px) auto;
            align-items: center;
            gap: 8px;
        }

        .posts-state-card {
            display: block;
            padding: 14px 16px;
            border: 1px solid #eee;
            border-radius: 8px;
            background: #fff;
            color: inherit;
        }

        .posts-state-card.is-selected {
            border-color: var(--primary, #0b2a97);
            box-shadow: 0 0 0 1px var(--primary, #0b2a97);
        }

        .posts-state-value {
            font-size: 24px;
            font-weight: 700;
            color: #000;
            line-height: 1.1;
        }

        [data-theme-version="dark"] .posts-state-card {
            background: transparent;
        }

        [data-theme-version="dark"] .posts-state-value {
            color: #fff;
        }

        .posts-content {
            min-width: 260px;
            max-width: 420px;
            white-space: normal;
        }

        .posts-insights {
            display: inline-flex;
            align-items: center;
            gap: 12px;
            padding: 4px 8px;
            border: 0;
            border-radius: 6px;
            background: transparent;
            color: inherit;
        }

        .posts-insights:not(:disabled):hover,
        .posts-insights:focus-visible {
            background: rgba(11, 42, 151, 0.08);
        }

        .posts-insight-figure i {
            margin-right: 5px;
            opacity: 0.6;
        }

        .posts-insight-metric {
            height: 100%;
            padding: 12px 14px;
            border: 1px solid rgba(128, 128, 128, 0.25);
            border-radius: 8px;
        }

        .posts-insight-value {
            font-size: 22px;
            font-weight: 700;
            line-height: 1.2;
        }

        @media (max-width: 991.98px) {
            .posts-filters {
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

<div class="card posts-card">
    <div class="card-header border-0 flex-wrap gap-3">
        <div>
            <h4 class="card-title mb-1">{{ $pageTitle }}</h4>
            <p class="mb-0 text-muted fs-13">{{ $canEditPosts ? 'Posts made in the CMS, and posts made directly on Facebook or Instagram.' : 'Posts published, scheduled or drafted through '.$serviceName.'.' }}</p>
        </div>
        @if ($postizConfigured)
            <a href="{{ route('cms.social-media-posts.create') }}" class="btn light btn-success btn-sm">
                <i class="fa-solid fa-plus me-1"></i>Create Post
            </a>
        @endif
    </div>
    <div class="card-body pt-0">
        @if (! $postizConfigured)
            <div class="alert alert-info mb-0">
                {{ $serviceName }} is not configured yet. Fill in <code>{{ $requiredSettings[0] }}</code> and <code>{{ $requiredSettings[1] }}</code> in the <code>.env</code> file to post from the CMS.
            </div>
        @else
            @if ($postizError)
                <div class="alert alert-danger">{{ $postizError }}</div>
            @endif
            @foreach ($historyErrors as $historyError)
                <div class="alert alert-warning">{{ $historyError }}</div>
            @endforeach
            <form id="socialMediaPostFilters" method="GET" action="{{ route('cms.social-media-posts.index') }}" class="posts-filters">
                <input type="month" name="month" class="form-control" value="{{ $month->format('Y-m') }}" aria-label="Month">
                <select name="account" class="form-select" aria-label="Filter by account">
                    <option value="">All linked accounts</option>
                    @foreach ($linkedAccounts as $linkedAccount)
                        <option value="{{ $linkedAccount->id }}" @selected($selectedAccountId === $linkedAccount->id)>{{ $linkedAccount->account_name }}</option>
                    @endforeach
                </select>
                <select name="state" class="form-select" aria-label="Filter by status">
                    <option value="">All statuses</option>
                    @foreach ($stateOptions as $stateKey => $stateOption)
                        <option value="{{ $stateKey }}" @selected($selectedState === $stateKey)>{{ $stateOption['label'] }}</option>
                    @endforeach
                </select>
                @if ($selectedAccountId || $selectedState)
                    <a href="{{ route('cms.social-media-posts.index', ['month' => $month->format('Y-m')]) }}" class="btn btn-light btn-sm">Reset</a>
                @endif
            </form>
        @endif
    </div>
</div>

@if ($postizConfigured && ! $postizError)
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-4 col-xl">
            <a href="{{ route('cms.social-media-posts.index', array_filter(['month' => $month->format('Y-m'), 'account' => $selectedAccountId])) }}" class="posts-state-card {{ $selectedState === null ? 'is-selected' : '' }}">
                <div class="posts-state-value">{{ $totalPosts }}</div>
                <div class="text-muted fs-13">All posts in {{ $month->format('F Y') }}</div>
            </a>
        </div>
        @foreach ($stateOptions as $stateKey => $stateOption)
            <div class="col-6 col-md-4 col-xl">
                <a href="{{ route('cms.social-media-posts.index', array_filter(['month' => $month->format('Y-m'), 'account' => $selectedAccountId, 'state' => $stateKey])) }}" class="posts-state-card {{ $selectedState === $stateKey ? 'is-selected' : '' }}">
                    <div class="posts-state-value">{{ $stateCounts[$stateKey] }}</div>
                    <div class="text-muted fs-13">{{ $stateOption['label'] }}</div>
                </a>
            </div>
        @endforeach
    </div>

    <div class="card posts-card">
        <div class="card-body table-card-body p-0">
            <div class="table-responsive">
                <table class="table table-bordered text-nowrap mb-0">
                    <thead>
                        <tr>
                            <th>Publish Date</th>
                            <th>Account</th>
                            <th>Content</th>
                            <th>Status</th>
                            <th>Insights</th>
                            <th>Link</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($posts as $post)
                            @php
                                $postAccount = $post['account'];
                                $isPlatformPost = $post['platformFigures'] !== null;
                                $postState = $stateOptions[$post['state']] ?? ['label' => $post['state'] !== '' ? $post['state'] : 'Unknown', 'badge' => 'badge-light'];
                            @endphp
                            <tr>
                                <td>{{ $post['publishedAt']?->format('d M Y H:i') ?? '-' }}</td>
                                <td>
                                    @if ($postAccount)
                                        <i class="{{ $platformOptions[$postAccount->platform]['icon'] ?? 'fa-solid fa-globe' }} me-1" aria-hidden="true"></i>
                                        <span class="fw-semibold text-black">{{ $postAccount->account_name }}</span>
                                        <div class="text-muted fs-12">{{ $postAccount->company?->name }}</div>
                                    @else
                                        <span class="fw-semibold text-black">{{ $post['channelName'] }}</span>
                                        <div class="text-muted fs-12">Not linked to a CMS account</div>
                                    @endif
                                </td>
                                <td class="posts-content">{{ $post['excerpt'] !== '' ? $post['excerpt'] : '-' }}</td>
                                <td>
                                    <span class="badge badge-sm light {{ $postState['badge'] }}">{{ $postState['label'] }}</span>
                                    @if ($isPlatformPost)
                                        <div class="text-muted fs-12 mt-1">Made outside the CMS</div>
                                    @endif
                                    @if ($post['error'])
                                        <div class="text-danger fs-12 mt-1 posts-content">{{ \Illuminate\Support\Str::limit($post['error'], 120) }}</div>
                                    @endif
                                </td>
                                <td>
                                    @if ($isPlatformPost)
                                        <span class="d-inline-flex gap-3 px-2 fs-13">
                                            @forelse ($post['platformFigures'] as $figureLabel => $figure)
                                                <span class="posts-insight-figure" title="{{ $figureLabel }}">
                                                    <i class="{{ $metricIcons[$figureLabel] }}" aria-hidden="true"></i><span class="visually-hidden">{{ $figureLabel }}: </span>{{ number_format($figure) }}
                                                </span>
                                            @empty
                                                -
                                            @endforelse
                                        </span>
                                    @elseif ($post['state'] === \App\Services\Postiz\PostizClient::STATE_PUBLISHED)
                                        <button
                                            type="button"
                                            class="posts-insights fs-13"
                                            data-insights-url="{{ route('cms.social-media-posts.insights', ['postId' => $post['id']]) }}"
                                            data-insights-title="{{ $postAccount?->account_name ?? $post['channelName'] }}"
                                            data-insights-subtitle="{{ collect([$platformOptions[$postAccount?->platform]['label'] ?? null, $post['publishedAt']?->format('d M Y H:i')])->filter()->implode(' · ') }}"
                                            disabled
                                        ><span class="text-muted">Loading&hellip;</span></button>
                                    @else
                                        -
                                    @endif
                                </td>
                                <td>
                                    @if ($post['releaseUrl'])
                                        <a href="{{ $post['releaseUrl'] }}" class="text-primary" target="_blank" rel="noopener noreferrer">
                                            View post<i class="fa-solid fa-arrow-up-right-from-square ms-1 fs-12" aria-hidden="true"></i>
                                        </a>
                                    @else
                                        -
                                    @endif
                                </td>
                                <td class="text-end">
                                    @php($isPublished = $post['state'] === \App\Services\Postiz\PostizClient::STATE_PUBLISHED)
                                    @if ($isPlatformPost)
                                        -
                                    @elseif (! $isPublished || $canEditPosts)
                                        @if (! $isPublished && $canEditPosts)
                                            <button
                                                type="button"
                                                class="btn btn-primary light btn-xs"
                                                data-edit-url="{{ route('cms.social-media-posts.update', ['postId' => $post['id']]) }}"
                                                data-edit-content="{{ $post['content'] }}"
                                                data-edit-date="{{ $post['publishedAt']?->format('Y-m-d\TH:i') }}"
                                                data-edit-title="{{ $postAccount?->account_name ?? $post['channelName'] }}"
                                            >
                                                <i class="bi bi-pencil-square me-1"></i>Edit
                                            </button>
                                        @endif
                                        <button
                                            type="button"
                                            class="btn btn-danger light btn-xs"
                                            data-delete-url="{{ route('cms.social-media-posts.destroy', ['postId' => $post['id'], 'month' => $month->format('Y-m')]) }}"
                                            data-delete-message="{{ match (true) {
                                                ! $canEditPosts => 'Delete this post from Postiz? Posts created together for other accounts are deleted too.',
                                                $isPublished => 'Delete this post from '.($platformOptions[$post['channelIdentifier']]['label'] ?? 'the platform').' permanently? Its likes and comments are lost too, and this cannot be undone.',
                                                default => 'Delete this post? It will not be published.',
                                            } }}"
                                        >
                                            <i class="bi bi-trash me-1"></i>Delete
                                        </button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="text-center text-muted py-4">No posts in {{ $month->format('F Y') }}.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="modal fade" id="postInsightsModal" tabindex="-1" aria-labelledby="postInsightsModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="postInsightsModalLabel">Insights</h5>
                        <div class="text-muted fs-13" id="postInsightsSubtitle"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2" id="postInsightsMetrics"></div>
                    <p class="text-muted fs-12 mb-0 mt-3">Totals since the post was published. {{ $serviceName === 'Postiz' ? 'Postiz refreshes them' : 'They are refreshed' }} at most once an hour, and the platform itself can lag behind.</p>
                </div>
            </div>
        </div>
    </div>

    @includeWhen($canEditPosts, 'cms.social-media-posts.partials.edit-modal')

    <form id="deleteSocialMediaPostForm" method="POST" class="d-none">
        @csrf
        @method('DELETE')
    </form>
@endif
@endsection

@section('script')
    <script src="{{ asset('assets/vendor/sweetalert2/sweetalert2.min.js') }}"></script>
    <script>
        (function () {
            var filterForm = document.getElementById('socialMediaPostFilters');

            if (filterForm) {
                filterForm.querySelectorAll('input, select').forEach(function (field) {
                    field.addEventListener('change', function () {
                        filterForm.submit();
                    });
                });
            }

            var deleteForm = document.getElementById('deleteSocialMediaPostForm');

            document.querySelectorAll('[data-delete-url]').forEach(function (button) {
                button.addEventListener('click', function () {
                    Swal.fire({
                        title: 'Delete Post',
                        text: button.getAttribute('data-delete-message'),
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: 'Delete',
                        cancelButtonText: 'Cancel',
                        confirmButtonColor: '#dc3545',
                        reverseButtons: true,
                        focusCancel: true
                    }).then(function (result) {
                        if (!result.isConfirmed) {
                            return;
                        }

                        deleteForm.action = button.getAttribute('data-delete-url');
                        deleteForm.submit();
                    });
                });
            });
        })();
    </script>
    @include('cms.social-media-posts.partials.insights-script')
    @stack('scripts')
@endsection
