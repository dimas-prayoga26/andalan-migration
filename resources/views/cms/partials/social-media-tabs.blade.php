@php
    $socialMediaTabs = [
        ['label' => 'Hub', 'icon' => 'fa-solid fa-chart-pie', 'route' => 'cms.social-media-hub.index', 'pages' => 'cms.social-media-hub.*'],
        ['label' => 'Accounts', 'icon' => 'fa-solid fa-users', 'route' => 'cms.social-media.index', 'pages' => 'cms.social-media.*'],
        ['label' => 'Posts', 'icon' => 'fa-solid fa-paper-plane', 'route' => 'cms.social-media-posts.index', 'pages' => 'cms.social-media-posts.*'],
    ];
@endphp

@once
    <style>
        .social-media-tabs {
            gap: 6px;
            padding: 6px;
            border-radius: 8px;
            background: #fff;
            width: fit-content;
            max-width: 100%;
            align-items: center;
        }

        .social-media-tabs-arrow {
            display: flex;
            align-items: center;
            padding: 0 2px;
            color: #9ca3af;
            font-size: 12px;
        }

        .social-media-tabs .nav-link {
            border-radius: 6px;
            color: #6b7280;
            padding: 8px 18px;
            font-weight: 500;
        }

        .social-media-tabs .nav-link.active {
            background: var(--bs-primary);
            color: #fff;
        }
    </style>
@endonce

<ul class="nav nav-pills social-media-tabs mb-4" aria-label="Social Media">
    @foreach ($socialMediaTabs as $socialMediaTab)
        @php
            $isCurrentSocialMediaTab = request()->routeIs($socialMediaTab['pages']);
        @endphp
        @unless ($loop->first)
            <li class="social-media-tabs-arrow" aria-hidden="true"><i class="fa-solid fa-chevron-right"></i></li>
        @endunless
        <li class="nav-item">
            <a class="nav-link{{ $isCurrentSocialMediaTab ? ' active' : '' }}" href="{{ route($socialMediaTab['route']) }}"{!! $isCurrentSocialMediaTab ? ' aria-current="page"' : '' !!}><i class="{{ $socialMediaTab['icon'] }} me-1" aria-hidden="true"></i>{{ $socialMediaTab['label'] }}</a>
        </li>
    @endforeach
</ul>
