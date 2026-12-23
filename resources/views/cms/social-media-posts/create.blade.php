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
        .post-form-card {
            border-radius: 8px;
        }

        .post-account-option {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 12px;
            border: 1px solid #eee;
            border-radius: 8px;
            cursor: pointer;
        }

        .post-account-option.is-unavailable {
            cursor: not-allowed;
            background: #fafafa;
            opacity: .7;
        }

        .post-account-option .form-check-input {
            margin: 0;
        }

        .post-type-options {
            display: flex;
            flex-wrap: wrap;
            gap: 16px;
        }

        .post-ai-panel {
            margin-bottom: 16px;
            padding: 16px;
            border: 1px solid var(--bs-border-color);
            border-radius: 8px;
        }

        .post-ai-option {
            height: 100%;
            padding: 16px;
            border: 1px solid var(--bs-border-color);
            border-radius: 8px;
        }

        .post-ai-option.is-used {
            border-color: var(--bs-success);
            box-shadow: inset 0 0 0 1px var(--bs-success);
        }

        .post-ai-caption {
            max-height: 320px;
            overflow-y: auto;
            overflow-wrap: anywhere;
            white-space: pre-wrap;
        }

        .post-ai-option.is-writing {
            border-color: var(--bs-primary);
        }

        .post-ai-progress {
            height: 6px;
        }

        .post-ai-progress .progress-bar {
            transition: width .3s ease;
        }

        .post-ai-image {
            overflow: hidden;
            background: var(--bs-secondary-bg);
            border-radius: 6px;
        }

        .post-ai-image img {
            display: block;
            width: 100%;
            height: 100%;
        }

        .post-ai-added {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 4px;
        }

        .post-ai-added img {
            height: 96px;
            border: 1px solid var(--bs-border-color);
            border-radius: 6px;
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

@include('partials.swal-alert', ['type' => 'error', 'message' => session('error')])

@php
    $selectedAccountIds = (array) old('account_ids', []);
    $selectedType = old('type', \App\Services\Postiz\PostizPostPayload::TYPE_SCHEDULE);
    $hasAvailableAccount = $accountOptions->contains('isAvailable', true);
    $mediaError = $errors->first('media') ?: $errors->first('media.*');
    $accountError = $errors->first('account_ids') ?: $errors->first('account_ids.*');
@endphp

<form method="POST" action="{{ route('cms.social-media-posts.store') }}" enctype="multipart/form-data">
    @csrf

    <div class="card post-form-card">
        <div class="card-header border-0">
            <div>
                <h4 class="card-title mb-1">{{ $pageTitle }}</h4>
                <p class="mb-0 text-muted fs-13">Write once and post to several accounts through {{ $serviceName }}.</p>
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

            <div class="row g-4">
                <div class="col-12">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                        <label class="form-label mb-0">Accounts</label>
                        @if ($hasAvailableAccount)
                            <div class="form-check mb-0">
                                <input class="form-check-input" type="checkbox" id="postSelectAllAccounts">
                                <label class="form-check-label fs-13" for="postSelectAllAccounts">Select all</label>
                            </div>
                        @endif
                    </div>

                    @if ($accountOptions->isEmpty())
                        <div class="alert alert-warning mb-0">
                            No active account is linked to a {{ $serviceName }} channel yet. Open
                            <a href="{{ route('cms.social-media.index') }}">Social Media</a>
                            and {{ $serviceName === 'Postiz' ? 'choose a Postiz channel when updating an account' : 'choose Connect to Meta for an account' }}.
                        </div>
                    @else
                        <div class="row g-2">
                            @foreach ($accountOptions as $accountOption)
                                @php
                                    $account = $accountOption['account'];
                                    $channel = $accountOption['channel'];
                                    $inputId = 'postAccount'.$loop->index;
                                @endphp
                                <div class="col-md-6 col-xl-4">
                                    <label class="post-account-option {{ $accountOption['isAvailable'] ? '' : 'is-unavailable' }}" for="{{ $inputId }}">
                                        <input
                                            class="form-check-input post-account-checkbox"
                                            type="checkbox"
                                            id="{{ $inputId }}"
                                            name="account_ids[]"
                                            value="{{ $account->id }}"
                                            @checked(in_array($account->id, $selectedAccountIds, true))
                                            @disabled(! $accountOption['isAvailable'])
                                        >
                                        <i class="{{ $platformOptions[$account->platform]['icon'] ?? 'fa-solid fa-globe' }} fs-4" aria-hidden="true"></i>
                                        <span class="min-w-0">
                                            <span class="d-block fw-semibold text-black text-truncate">{{ $account->account_name }}</span>
                                            <span class="d-block text-muted fs-12 text-truncate">
                                                {{ $account->company?->name }}
                                                @if (! $channel)
                                                    · Channel not found in {{ $serviceName }}
                                                @elseif ($channel['disabled'])
                                                    · {{ $serviceName === 'Postiz' ? 'Channel disabled in Postiz' : 'Access expired: sign in to Meta again from the Hub' }}
                                                @endif
                                            </span>
                                        </span>
                                    </label>
                                </div>
                            @endforeach
                        </div>
                    @endif
                    @if ($accountError)
                        <div class="invalid-feedback d-block">{{ $accountError }}</div>
                    @endif
                </div>

                <div class="col-12">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                        <label class="form-label mb-0" for="postContent">Caption</label>
                        <button type="button" class="btn btn-outline-primary btn-sm" id="postAiToggle" aria-controls="postAiPanel" aria-expanded="false">
                            <i class="fa-solid fa-wand-magic-sparkles me-1" aria-hidden="true"></i>Generate with AI
                        </button>
                    </div>
                    @include('cms.social-media-posts.partials.ai-shared')
                    @include('cms.social-media-posts.partials.ai-captions')
                    <div class="d-none d-flex flex-wrap align-items-center gap-2 mb-2 fs-13" id="postAiUsed">
                        <span class="text-success" id="postAiUsedLabel"></span>
                        <button type="button" class="btn btn-link btn-sm p-0" id="postAiUndo">Undo</button>
                    </div>
                    <textarea id="postContent" name="content" class="form-control @error('content') is-invalid @enderror" rows="6" maxlength="5000" required>{{ old('content') }}</textarea>
                    <div class="form-text"><span id="postContentCount">0</span>/5000 characters. Each platform still applies its own limit, for example 280 on X and 2,200 on Instagram.</div>
                    @error('content')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>

                <div class="col-12">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                        <label class="form-label mb-0" for="postMedia">Images or Video</label>
                        <button type="button" class="btn btn-outline-primary btn-sm" id="postImageToggle" aria-controls="postImagePanel" aria-expanded="false">
                            <i class="fa-solid fa-wand-magic-sparkles me-1" aria-hidden="true"></i>Generate image with AI
                        </button>
                    </div>
                    @include('cms.social-media-posts.partials.ai-images')
                    <div class="d-none d-flex flex-wrap gap-3 mb-2" id="postImageAdded"></div>
                    <input
                        type="file"
                        id="postMedia"
                        name="media[]"
                        class="form-control {{ $mediaError ? 'is-invalid' : '' }}"
                        accept="image/jpeg,image/png,image/gif,image/webp,video/mp4"
                        multiple
                    >
                    <div class="form-text">Up to {{ $maxMediaFiles }} files, 50 MB each. Instagram, TikTok and YouTube need at least one image or video.</div>
                    @if ($mediaError)
                        <div class="invalid-feedback">{{ $mediaError }}</div>
                    @endif
                </div>

                <div class="col-md-6">
                    <label class="form-label d-block">Publish</label>
                    <div class="post-type-options">
                        @foreach ([
                            \App\Services\Postiz\PostizPostPayload::TYPE_SCHEDULE => 'Schedule',
                            \App\Services\Postiz\PostizPostPayload::TYPE_NOW => 'Post now',
                            \App\Services\Postiz\PostizPostPayload::TYPE_DRAFT => 'Save as draft',
                        ] as $typeValue => $typeLabel)
                            <div class="form-check">
                                <input class="form-check-input post-type-radio" type="radio" name="type" id="postType{{ ucfirst($typeValue) }}" value="{{ $typeValue }}" @checked($selectedType === $typeValue)>
                                <label class="form-check-label" for="postType{{ ucfirst($typeValue) }}">{{ $typeLabel }}</label>
                            </div>
                        @endforeach
                    </div>
                    @error('type')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>

                <div class="col-md-6" id="postScheduleField">
                    <label class="form-label" for="postScheduledAt">Publish Date &amp; Time ({{ config('app.timezone') }})</label>
                    <input
                        type="datetime-local"
                        id="postScheduledAt"
                        name="scheduled_at"
                        class="form-control @error('scheduled_at') is-invalid @enderror"
                        value="{{ old('scheduled_at', $defaultScheduleAt->format('Y-m-d\TH:i')) }}"
                    >
                    @error('scheduled_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
        </div>
        <div class="card-footer d-flex justify-content-between">
            <a href="{{ route('cms.social-media-posts.index') }}" class="btn btn-light">Close</a>
            <button type="submit" class="btn btn-success" @disabled(! $hasAvailableAccount)>
                <i class="fa-regular fa-paper-plane me-1"></i>Submit Post
            </button>
        </div>
    </div>
</form>
@endsection

@section('script')
    <script>
        (function () {
            var content = document.getElementById('postContent');
            var contentCount = document.getElementById('postContentCount');
            var scheduleField = document.getElementById('postScheduleField');
            var scheduledAt = document.getElementById('postScheduledAt');
            var selectAll = document.getElementById('postSelectAllAccounts');
            var accountCheckboxes = Array.prototype.slice.call(document.querySelectorAll('.post-account-checkbox:not(:disabled)'));

            function updateCount() {
                contentCount.textContent = content.value.length;
            }

            function updateScheduleField() {
                var checkedType = document.querySelector('.post-type-radio:checked');
                var type = checkedType ? checkedType.value : '';

                scheduleField.classList.toggle('d-none', type === 'now');
                scheduledAt.required = type === 'schedule';
            }

            content.addEventListener('input', updateCount);
            document.querySelectorAll('.post-type-radio').forEach(function (radio) {
                radio.addEventListener('change', updateScheduleField);
            });

            if (selectAll) {
                selectAll.checked = accountCheckboxes.length > 0 && accountCheckboxes.every(function (checkbox) {
                    return checkbox.checked;
                });
                selectAll.addEventListener('change', function () {
                    accountCheckboxes.forEach(function (checkbox) {
                        checkbox.checked = selectAll.checked;
                    });
                });
            }

            updateCount();
            updateScheduleField();
        })();
    </script>
    @stack('scripts')
@endsection
