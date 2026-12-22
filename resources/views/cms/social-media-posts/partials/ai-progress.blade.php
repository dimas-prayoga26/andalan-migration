{{-- What Claude is doing right now, filled in by postAi.progress(). --}}
<div class="mt-3 d-none" id="{{ $id }}">
    <div class="d-flex align-items-center gap-2 fs-13 text-muted">
        <span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span>
        <span class="post-ai-progress-message" role="status"></span>
        <span class="post-ai-progress-seconds" aria-hidden="true"></span>
    </div>
    <div class="progress mt-2 post-ai-progress" aria-hidden="true">
        <div class="progress-bar progress-bar-striped progress-bar-animated"></div>
    </div>
</div>
