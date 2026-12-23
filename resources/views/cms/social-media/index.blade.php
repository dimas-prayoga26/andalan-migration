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
        .cms-table-card {
            border-radius: 8px;
        }

        .cms-list-actions {
            display: grid;
            grid-template-columns: minmax(240px, 320px) auto;
            align-items: center;
            gap: 8px;
            margin-left: auto;
        }

        .cms-list-actions .btn {
            min-height: 42px;
            white-space: nowrap;
        }

        #datatable_wrapper .dataTables_filter,
        #datatable_wrapper .dataTables_length {
            display: none;
        }

        @media (max-width: 575.98px) {
            .cms-list-actions {
                grid-template-columns: minmax(0, 1fr);
                width: 100%;
            }

            .cms-list-actions .btn {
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

<div class="card cms-table-card">
    <div class="card-header border-0 flex-wrap gap-3">
        <div>
            <h4 class="card-title mb-1">{{ $pageTitle }}</h4>
            <p class="mb-0 text-muted fs-13">Manage the social media accounts owned by each company.</p>
        </div>
        <div class="cms-list-actions">
            <div class="input-group">
                <span class="input-group-text bg-white" aria-hidden="true">
                    <i class="fa-solid fa-magnifying-glass"></i>
                </span>
                <input
                    id="socialMediaTableSearch"
                    type="search"
                    class="form-control"
                    placeholder="Search social media"
                    autocomplete="off"
                    aria-label="Search social media"
                >
            </div>
        </div>
    </div>

    @include('partials.swal-alert', ['type' => 'success', 'message' => session('status')])

    @include('partials.swal-alert', ['type' => 'error', 'message' => session('error')])

    <div class="card-body table-card-body p-0">
        <div class="table-responsive">
            <table id="datatable" class="table table-bordered text-nowrap w-100"></table>
        </div>
    </div>
</div>

<form id="socialMediaConnectForm" method="POST" class="d-none">
    @csrf
</form>
@endsection

@section('script')
    <script src="{{ asset('assets/vendor/datatables/js/jquery.dataTables.bundle.min.js') }}"></script>
    <script src="{{ asset('assets/vendor/sweetalert2/sweetalert2.min.js') }}"></script>
    <script>
        var csrfToken = @json(csrf_token());
        var deleteUrlTemplate = @json(route('cms.social-media.destroy', ['socialMediaAccount' => '__ID__']));
        var disconnectUrlTemplate = @json(route('cms.social-media.disconnect', ['socialMediaAccount' => '__ID__']));
        var connectUrlTemplate = @json(route('cms.social-media.connect', ['socialMediaAccount' => '__ID__']));
        var platformOptions = @json($platformOptions);
        var metaPlatforms = @json($metaPlatforms);

        function findAccount(id) {
            return $('#datatable').DataTable().rows().data().toArray().find(function (row) {
                return String(row.id) === String(id);
            });
        }

        function disconnectData(id) {
            var account = findAccount(id);

            Swal.fire({
                title: 'Disconnect Social Media',
                // Row values arrive HTML-escaped from the server, so they are safe to show as HTML here.
                html: (account
                    ? 'Disconnect ' + platformLabel(account.platform) + ' account <strong>' + account.account_name + '</strong>?'
                    : 'Disconnect this social media account?')
                    + '<p class="text-muted fs-13 mt-3 mb-0">The account stays in this list, so you can connect it again later with Connect to Meta. '
                    + 'Its scheduled posts will not be published and its post history leaves the Posts tab. Posts already published stay on the platform.</p>',
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Disconnect',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#f59e0b',
                reverseButtons: true,
                focusCancel: true
            }).then(function (result) {
                if (!result.isConfirmed) {
                    return;
                }

                $.ajax({
                    url: disconnectUrlTemplate.replace('__ID__', encodeURIComponent(id)),
                    type: 'POST',
                    dataType: 'json',
                    headers: { 'X-CSRF-TOKEN': csrfToken }
                }).done(function (response) {
                    Swal.fire({ icon: 'success', title: 'Berhasil', text: response.message });
                    $('#datatable').DataTable().ajax.reload(null, false);
                }).fail(function (xhr) {
                    Swal.fire({ icon: 'error', title: 'Gagal', text: xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Social media gagal di-disconnect.' });
                });
            });
        }

        function connectData(id) {
            var form = document.getElementById('socialMediaConnectForm');

            form.action = connectUrlTemplate.replace('__ID__', encodeURIComponent(id));
            form.submit();
        }

        function platformLabel(platform) {
            return platformOptions[platform] ? platformOptions[platform].label : platform;
        }

        function deleteData(id) {
            var account = findAccount(id);

            var isLinkedToPostiz = Boolean(account && account.postiz_integration_id);

            Swal.fire({
                title: 'Delete Social Media',
                // Row values arrive HTML-escaped from the server, so they are safe to show as HTML here.
                html: (account
                    ? 'Delete ' + platformLabel(account.platform) + ' account <strong>' + account.account_name + '</strong>?'
                    : 'Delete this social media account?')
                    + (isLinkedToPostiz
                        ? '<p class="text-muted fs-13 mt-3 mb-0">It will also be disconnected from {{ $serviceName }}: its scheduled posts will not be published and its post history leaves the Posts tab. '
                            + 'Posts already on ' + platformLabel(account.platform) + ' stay there. To keep the account for later, use Disconnect instead.</p>'
                        : ''),
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: isLinkedToPostiz ? 'Delete and disconnect' : 'Delete',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#dc3545',
                reverseButtons: true,
                focusCancel: true
            }).then(function (result) {
                if (!result.isConfirmed) {
                    return;
                }

                $.ajax({
                    url: deleteUrlTemplate.replace('__ID__', encodeURIComponent(id)),
                    type: 'DELETE',
                    dataType: 'json',
                    headers: { 'X-CSRF-TOKEN': csrfToken }
                }).done(function (response) {
                    Swal.fire({ icon: 'success', title: 'Berhasil', text: response.message });
                    $('#datatable').DataTable().ajax.reload(null, false);
                }).fail(function (xhr) {
                    Swal.fire({ icon: 'error', title: 'Gagal', text: xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Social media gagal dihapus.' });
                });
            });
        }

        $(function () {
            if (!window.jQuery || !jQuery.fn.DataTable) {
                return;
            }

            var editUrlTemplate = @json(route('cms.social-media.edit', ['socialMediaAccount' => '__ID__']));

            function platformCell(platform) {
                var icon = platformOptions[platform] ? platformOptions[platform].icon : 'fa-solid fa-globe';

                return '<i class="' + icon + ' me-2" aria-hidden="true"></i>' + platformLabel(platform);
            }

            function profileLink(url) {
                if (!url) {
                    return '-';
                }

                return '<a href="' + url + '" class="text-primary" target="_blank" rel="noopener noreferrer">'
                    + 'Open profile<i class="fa-solid fa-arrow-up-right-from-square ms-1 fs-12" aria-hidden="true"></i></a>';
            }

            function statusBadge(isActive) {
                var active = isActive === true || isActive === 1 || isActive === '1' || isActive === 'true';
                var statusClass = active ? 'badge-success' : 'badge-danger';
                var statusLabel = active ? 'Active' : 'Inactive';

                return '<span class="badge badge-sm light ' + statusClass + '">' + statusLabel + '</span>';
            }

            function statCell(row, name) {
                return row.stats && row.stats[name] !== null ? Number(row.stats[name]).toLocaleString('en-US') : '-';
            }

            function connectionBadge(postizIntegrationId) {
                return postizIntegrationId
                    ? '<span class="badge badge-sm light badge-info"><i class="fa-solid fa-link me-1" aria-hidden="true"></i>Connected</span>'
                    : '<span class="badge badge-sm light badge-light">Not connected</span>';
            }

            function actionButtons(row) {
                var editUrl = editUrlTemplate.replace('__ID__', encodeURIComponent(row.id));
                var items = ['<li><a class="dropdown-item" href="' + editUrl + '"><i class="bi bi-pencil-square"></i>Update</a></li>'];

                if (row.postiz_integration_id) {
                    items.push('<li><button type="button" class="dropdown-item text-warning" onclick="disconnectData(\'' + row.id + '\')"><i class="bi bi-plug"></i>Disconnect</button></li>');
                } else if (metaPlatforms.indexOf(row.platform) !== -1) {
                    items.push('<li><button type="button" class="dropdown-item text-primary" onclick="connectData(\'' + row.id + '\')"><i class="fa-brands fa-meta" aria-hidden="true"></i>Connect to Meta</button></li>');
                }

                items.push('<li><button type="button" class="dropdown-item text-danger" onclick="deleteData(\'' + row.id + '\')"><i class="bi bi-trash"></i>Delete</button></li>');

                return actionMenu(items);
            }

            var socialMediaTable = jQuery('#datatable').DataTable({
                ajax: '{{ route('cms.social-media.datatable') }}',
                autoWidth: false,
                order: [[0, 'asc']],
                pageLength: 10,
                language: {
                    emptyTable: 'No social media accounts yet. Add one from the Hub tab.'
                },
                processing: true,
                serverSide: true,
                columns: [
                    {
                        title: 'Company',
                        data: 'company.name',
                        name: 'company.name',
                        className: 'fw-semibold text-black'
                    },
                    {
                        title: 'Platform',
                        data: 'platform',
                        name: 'platform',
                        render: function (data) {
                            return platformCell(data);
                        }
                    },
                    {
                        title: 'Account Name',
                        data: 'account_name',
                        name: 'account_name'
                    },
                    {
                        title: 'Username',
                        data: 'username',
                        name: 'username'
                    },
                    {
                        title: 'Profile Link',
                        data: 'url',
                        name: 'url',
                        orderable: false,
                        render: function (data) {
                            return profileLink(data);
                        }
                    },
                    {
                        title: 'Followers',
                        data: null,
                        name: 'stats_followers',
                        orderable: false,
                        searchable: false,
                        className: 'text-end',
                        render: function (data, type, row) {
                            return statCell(row, 'followers');
                        }
                    },
                    {
                        title: 'Following',
                        data: null,
                        name: 'stats_following',
                        orderable: false,
                        searchable: false,
                        className: 'text-end',
                        render: function (data, type, row) {
                            return statCell(row, 'following');
                        }
                    },
                    {
                        title: 'Posts',
                        data: null,
                        name: 'stats_posts',
                        orderable: false,
                        searchable: false,
                        className: 'text-end',
                        render: function (data, type, row) {
                            return statCell(row, 'posts');
                        }
                    },
                    {
                        title: 'Connection',
                        data: 'postiz_integration_id',
                        name: 'postiz_integration_id',
                        orderable: false,
                        searchable: false,
                        render: function (data) {
                            return connectionBadge(data);
                        }
                    },
                    {
                        title: 'Status',
                        data: 'is_active',
                        name: 'is_active',
                        searchable: false,
                        render: function (data) {
                            return statusBadge(data);
                        }
                    },
                    {
                        title: 'Action',
                        data: null,
                        name: 'action',
                        orderable: false,
                        searchable: false,
                        className: 'text-end',
                        render: function (data, type, row) {
                            return actionButtons(row);
                        }
                    }
                ],
                language: {
                    emptyTable: 'No social media data available.',
                    info: 'Showing _START_ to _END_ of _TOTAL_ entries',
                    infoEmpty: 'Showing 0 to 0 of 0 entries',
                    infoFiltered: '(filtered from _MAX_ total entries)',
                    processing: 'Loading...',
                    zeroRecords: 'No matching social media found.'
                }
            });

            var searchInput = document.getElementById('socialMediaTableSearch');
            var searchTimeout = null;

            if (searchInput) {
                searchInput.addEventListener('input', function () {
                    window.clearTimeout(searchTimeout);

                    searchTimeout = window.setTimeout(function () {
                        socialMediaTable.search(searchInput.value).draw();
                    }, 400);
                });
            }
        });
    </script>
    @stack('scripts')
@endsection
