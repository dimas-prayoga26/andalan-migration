@if ($postiz['configured'] && ! $postiz['error'])
    <button type="button" class="btn light btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#socialMediaConnectModal">
        <i class="fa-solid fa-plus me-1"></i>Add Social Media
    </button>
@else
    <span class="d-inline-block" tabindex="0" title="{{ $serviceName }} must be connected before accounts can be added.">
        <button type="button" class="btn light btn-success btn-sm" disabled>
            <i class="fa-solid fa-plus me-1"></i>Add Social Media
        </button>
    </span>
@endif
