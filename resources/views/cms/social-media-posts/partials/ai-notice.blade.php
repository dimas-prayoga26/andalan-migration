@if (! $isAiConfigured)
    <div class="alert alert-warning mb-3">{{ \App\Services\Claude\ClaudeException::notConfigured()->getMessage() }}</div>
@endif
