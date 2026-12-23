@php($channelStat = $account->channel?->latestStat)
@if ($channelStat)
    <dl class="social-account-stats" title="Recorded {{ $channelStat->updated_at?->format('d M Y H:i') }}">
        @foreach (['Followers' => $channelStat->followers, 'Following' => $channelStat->following, 'Posts' => $channelStat->posts] as $statLabel => $statValue)
            @if ($statValue !== null)
                <div>
                    <dt>{{ $statLabel }}</dt>
                    <dd>{{ number_format($statValue) }}</dd>
                </div>
            @endif
        @endforeach
    </dl>
@endif
