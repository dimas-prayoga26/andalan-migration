{{-- Changes the caption or schedule of a post that is not published yet. --}}
@php
    $hasEditErrors = $errors->hasAny(['content', 'type', 'scheduled_at']);
@endphp
<div class="modal fade" id="postEditModal" tabindex="-1" aria-labelledby="postEditModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content" id="postEditForm">
            @csrf
            @method('PATCH')
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="postEditModalLabel">Edit Post</h5>
                    <div class="text-muted fs-13" id="postEditSubtitle"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="postEditContent">Caption</label>
                    <textarea id="postEditContent" name="content" class="form-control" rows="6" maxlength="5000" required></textarea>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="postEditType">Publish</label>
                    <select id="postEditType" name="type" class="form-select">
                        <option value="{{ \App\Services\Postiz\PostizPostPayload::TYPE_SCHEDULE }}">Schedule</option>
                        <option value="{{ \App\Services\Postiz\PostizPostPayload::TYPE_NOW }}">Post now</option>
                        <option value="{{ \App\Services\Postiz\PostizPostPayload::TYPE_DRAFT }}">Save as draft</option>
                    </select>
                </div>
                <div id="postEditScheduleField">
                    <label class="form-label" for="postEditScheduledAt">Publish Date &amp; Time ({{ config('app.timezone') }})</label>
                    <input type="datetime-local" id="postEditScheduledAt" name="scheduled_at" class="form-control">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm">Save</button>
            </div>
        </form>
    </div>
</div>

@if ($hasEditErrors)
    @include('partials.swal-alert', ['type' => 'error', 'title' => 'The post was not changed.', 'message' => $errors->first()])
@endif

@push('scripts')
    <script>
        (function () {
            var modalElement = document.getElementById('postEditModal');
            var form = document.getElementById('postEditForm');
            var content = document.getElementById('postEditContent');
            var type = document.getElementById('postEditType');
            var scheduledAt = document.getElementById('postEditScheduledAt');
            var scheduleField = document.getElementById('postEditScheduleField');

            function updateScheduleField() {
                var isScheduled = type.value === 'schedule';

                scheduleField.classList.toggle('d-none', !isScheduled);
                scheduledAt.required = isScheduled;
                scheduledAt.disabled = !isScheduled;
            }

            document.querySelectorAll('[data-edit-url]').forEach(function (button) {
                button.addEventListener('click', function () {
                    form.action = button.getAttribute('data-edit-url');
                    content.value = button.getAttribute('data-edit-content');
                    scheduledAt.value = button.getAttribute('data-edit-date');
                    type.value = 'schedule';
                    document.getElementById('postEditSubtitle').textContent = button.getAttribute('data-edit-title');
                    updateScheduleField();
                    window.bootstrap.Modal.getOrCreateInstance(modalElement).show();
                });
            });

            type.addEventListener('change', updateScheduleField);
        })();
    </script>
@endpush
