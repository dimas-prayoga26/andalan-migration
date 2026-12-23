<?php

use App\Http\Controllers\ActivityScheduleController;
use App\Http\Controllers\AdminAttendance\AttendanceLeaveController as AdminAttendanceLeaveController;
use App\Http\Controllers\AdminAttendance\AttendanceOvertimeController as AdminAttendanceOvertimeController;
use App\Http\Controllers\AdminAttendance\AttendanceOverviewController as AdminAttendanceOverviewController;
use App\Http\Controllers\AdminAttendance\AttendanceRecapController as AdminAttendanceRecapController;
use App\Http\Controllers\AppNotificationController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AuthorizationController;
use App\Http\Controllers\Cms\SocialMediaCaptionController as CmsSocialMediaCaptionController;
use App\Http\Controllers\Cms\SocialMediaConnectionController as CmsSocialMediaConnectionController;
use App\Http\Controllers\Cms\SocialMediaController as CmsSocialMediaController;
use App\Http\Controllers\Cms\SocialMediaHubController as CmsSocialMediaHubController;
use App\Http\Controllers\Cms\SocialMediaImageController as CmsSocialMediaImageController;
use App\Http\Controllers\Cms\SocialMediaMetaConnectionController as CmsSocialMediaMetaConnectionController;
use App\Http\Controllers\Cms\SocialMediaPostController as CmsSocialMediaPostController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DirectorAttendance\DirectorAttendanceController;
use App\Http\Controllers\DirectorAttendance\DirectorAttendanceOvertimeController;
use App\Http\Controllers\DirectorAttendance\DirectorAttendanceTaskController;
use App\Http\Controllers\EmailManagementController;
use App\Http\Controllers\EmployeeDataController;
use App\Http\Controllers\GoogleDriveOAuthController;
use App\Http\Controllers\HrMeetingController;
use App\Http\Controllers\MailController;
use App\Http\Controllers\PicAttendance\PicAttendanceController;
use App\Http\Controllers\PicAttendance\PicAttendanceLeaveController;
use App\Http\Controllers\PicAttendance\PicAttendanceOvertimeController;
use App\Http\Controllers\PicAttendance\PicAttendanceTaskController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectManagement\OverviewController as ProjectManagementOverviewController;
use App\Http\Controllers\ProjectManagement\ProjectController as ProjectManagementProjectController;
use App\Http\Controllers\ProjectManagement\TaskListController as ProjectManagementTaskListController;
use App\Http\Controllers\RegionController;
use App\Http\Controllers\Settings\AttendanceRuleController as SettingsAttendanceRuleController;
use App\Http\Controllers\Settings\CompanyController as SettingsCompanyController;
use App\Http\Controllers\Settings\DivisionController as SettingsDivisionController;
use App\Http\Controllers\Settings\OfficeLocationController as SettingsOfficeLocationController;
use App\Http\Controllers\Settings\PositionController as SettingsPositionController;
use App\Http\Controllers\SocialMediaMediaController;
use App\Http\Controllers\StaffAttendance\AttendanceBusinessTripCashAdvanceController;
use App\Http\Controllers\StaffAttendance\AttendanceBusinessTripController;
use App\Http\Controllers\StaffAttendance\AttendanceBusinessTripReimbursementController;
use App\Http\Controllers\StaffAttendance\AttendanceController;
use App\Http\Controllers\StaffAttendance\AttendanceLeaveRequestController;
use App\Http\Controllers\StaffAttendance\AttendanceOvertimeController;
use App\Http\Controllers\StaffAttendance\AttendanceReportController;
use App\Http\Controllers\TalentAcquisitionController;
use App\Http\Controllers\UserActivityLogController;
use App\Services\Employee\EmployeeDataWizardService;
use Illuminate\Support\Facades\Route;

// Media of social media posts, downloaded by Meta through a signed link
Route::get('/social-media-media/{socialMediaPost}/{index}', [SocialMediaMediaController::class, 'show'])
    ->whereNumber('index')
    ->middleware('signed:relative')
    ->name('social-media-media.show');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/user-activity-log', [UserActivityLogController::class, 'store'])->name('user-activity-log.store');
    Route::get('/notifications/{appNotification}/open', [AppNotificationController::class, 'open'])->name('notifications.open');

    Route::get('/', [DashboardController::class, 'index'])
        ->middleware('position.permission:view-dashboard')
        ->name('dashboard');

    Route::get('/profile', [ProfileController::class, 'index'])->name('profile');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password.update');
    Route::post('/profile/photo', [ProfileController::class, 'updatePhoto'])->name('profile.photo.update');
    Route::put('/profile/employee-data/{employeeDataStep}', [ProfileController::class, 'updateEmployeeData'])
        ->whereIn('employeeDataStep', EmployeeDataWizardService::SELF_SERVICE_STEPS)
        ->name('profile.employee-data.update');
    Route::post('/profile/employee-documents', [ProfileController::class, 'storeEmployeeDocument'])->name('profile.employee-documents.store');
    Route::get('/profile/employee-documents/{employeeDocument}', [ProfileController::class, 'showEmployeeDocument'])->name('profile.employee-documents.show');
    Route::delete('/profile/employee-documents/{employeeDocument}', [ProfileController::class, 'destroyEmployeeDocument'])->name('profile.employee-documents.destroy');
    Route::get('/regions/provinces', [RegionController::class, 'provinces'])->name('regions.provinces');
    Route::get('/regions/regencies/{provinceCode}', [RegionController::class, 'regencies'])->where('provinceCode', '\d{2}')->name('regions.regencies');
    Route::get('/regions/districts/{regencyCode}', [RegionController::class, 'districts'])->where('regencyCode', '\d{2}\.\d{2}')->name('regions.districts');
    Route::get('/regions/villages/{districtCode}', [RegionController::class, 'villages'])->where('districtCode', '\d{2}\.\d{2}\.\d{2}')->name('regions.villages');
    Route::get('/google-drive/oauth/access-token', [GoogleDriveOAuthController::class, 'accessToken'])->name('google-drive.oauth.access-token');
    Route::post('/google-drive/oauth/exchange-code', [GoogleDriveOAuthController::class, 'exchangeCode'])->name('google-drive.oauth.exchange-code');
    // Activity Schedule
    Route::middleware('position.permission:view-calendar')->group(function (): void {
        Route::get('/activity-schadule', [ActivityScheduleController::class, 'index'])->name('activity-schadule');
        Route::get('/activity-schadule/events', [ActivityScheduleController::class, 'events'])->name('activity-schadule.events');
    });

    // Project Management
    Route::middleware('position.permission:view-timesheet-reporting')->group(function (): void {
        Route::get('/project-management/overview', ProjectManagementOverviewController::class)->name('project_management');
        Route::get('/project-management/task-list', [ProjectManagementTaskListController::class, 'index'])->name('project_management.task_list');
        Route::get('/project-management/task-list/filter', [ProjectManagementTaskListController::class, 'filter'])->name('project_management.task_list.filter');
        Route::post('/project-management/task-list/tasks', [ProjectManagementTaskListController::class, 'storeTask'])->name('project_management.task_list.tasks.store');
        Route::put('/project-management/task-list/tasks/{projectTask}', [ProjectManagementTaskListController::class, 'updateTask'])->name('project_management.task_list.tasks.update');
        Route::patch('/project-management/task-list/tasks/{projectTask}/status', [ProjectManagementTaskListController::class, 'updateTaskStatus'])->name('project_management.task_list.tasks.status.update');
        Route::patch('/project-management/task-list/tasks/{projectTask}/complete', [ProjectManagementTaskListController::class, 'completeTask'])->name('project_management.task_list.tasks.complete');
        Route::delete('/project-management/task-list/tasks/{projectTask}', [ProjectManagementTaskListController::class, 'destroyTask'])->name('project_management.task_list.tasks.destroy');
        Route::get('/project-management/projects', [ProjectManagementProjectController::class, 'index'])->name('project_management.projects');
        Route::post('/project-management/projects', [ProjectManagementProjectController::class, 'storeProject'])->name('project_management.projects.store');
        Route::put('/project-management/projects/{project}', [ProjectManagementProjectController::class, 'updateProject'])->name('project_management.projects.update');
        Route::delete('/project-management/projects/{project}', [ProjectManagementProjectController::class, 'destroyProject'])->name('project_management.projects.destroy');
        Route::get('/project-management/projects/detail', [ProjectManagementProjectController::class, 'detailFallback'])->name('project_management.projects.detail.fallback');
        Route::get('/project-management/projects/{project}', [ProjectManagementProjectController::class, 'detail'])->name('project_management.projects.detail');
        Route::patch('/project-management/projects/{project}/event-divisions/{eventDivision}/google-drive', [ProjectManagementProjectController::class, 'updateEventDivisionGoogleDrive'])->name('project_management.projects.event-divisions.google-drive.update');
        Route::post('/project-management/projects/{project}/tasks', [ProjectManagementProjectController::class, 'storeTask'])->name('project_management.projects.tasks.store');
        Route::put('/project-management/projects/{project}/tasks/{projectTask}', [ProjectManagementProjectController::class, 'updateTask'])->name('project_management.projects.tasks.update');
        Route::patch('/project-management/projects/{project}/tasks/{projectTask}/toggle', [ProjectManagementProjectController::class, 'toggleTask'])->name('project_management.projects.tasks.toggle');
        Route::delete('/project-management/projects/{project}/tasks/{projectTask}', [ProjectManagementProjectController::class, 'destroyTask'])->name('project_management.projects.tasks.destroy');
        Route::get('/project-management/detail', [ProjectManagementProjectController::class, 'detailFallback'])->name('project_management.detail');
    });

    // Administration & Finance
    Route::middleware('position.permission:view-administration-finance-email')
        ->prefix('administration-finance/email')
        ->name('administration-finance.email.')
        ->group(function (): void {
            Route::get('/', [MailController::class, 'index'])->name('index');
            Route::post('/select', [MailController::class, 'selectAccount'])->name('select');
            Route::post('/check', [MailController::class, 'checkEmail'])->name('check');
            Route::post('/login', [MailController::class, 'authenticate'])->name('login');
            Route::get('/inbox', [MailController::class, 'inbox'])->name('inbox');
            Route::get('/sent', [MailController::class, 'sent'])->name('sent');
            Route::post('/delete', [MailController::class, 'destroy'])->name('destroy');
            Route::post('/mark-all-read', [MailController::class, 'markAllAsRead'])->name('mark-all-read');
            Route::get('/compose', [MailController::class, 'compose'])->name('compose');
            Route::post('/send', [MailController::class, 'send'])->name('send');
            Route::get('/read/{uid}/attachments/{attachment}', [MailController::class, 'attachment'])->whereNumber('uid')->whereNumber('attachment')->name('attachment');
            Route::post('/read/{uid}/reply', [MailController::class, 'reply'])->whereNumber('uid')->name('reply');
            Route::get('/read/{uid?}', [MailController::class, 'read'])->whereNumber('uid')->name('read');
            Route::post('/logout', [MailController::class, 'logout'])->name('logout');
        });

    Route::redirect('/applicant/email', '/administration-finance/email');

    // Applicant
    Route::middleware('position.permission:view-talent-acquisition')->group(function (): void {
        Route::get('/applicant', [TalentAcquisitionController::class, 'applicants'])->name('applicant');
        Route::get('/applicant/datatable', [TalentAcquisitionController::class, 'applicantsDatatable'])->name('applicant.datatable');
        Route::get('/applicant/job-vacancies', [TalentAcquisitionController::class, 'jobVacancies'])->name('applicant.job_vacancies');
        Route::get('/applicant/job-vacancies/datatable', [TalentAcquisitionController::class, 'jobVacanciesDatatable'])->name('applicant.job_vacancies.datatable');
        Route::get('/applicant/job-vacancies/create', [TalentAcquisitionController::class, 'createJobVacancy'])->name('applicant.job_vacancies.create');
        Route::post('/applicant/job-vacancies', [TalentAcquisitionController::class, 'storeJobVacancy'])->name('applicant.job_vacancies.store');
        Route::patch('/applicant/job-vacancies/{jobVacancy}/status', [TalentAcquisitionController::class, 'updateJobVacancyStatus'])->name('applicant.job_vacancies.status.update');
        Route::get('/applicant/job-vacancies/{jobVacancy}/edit', [TalentAcquisitionController::class, 'editJobVacancy'])->name('applicant.job_vacancies.edit');
        Route::patch('/applicant/job-vacancies/{jobVacancy}', [TalentAcquisitionController::class, 'updateJobVacancy'])->name('applicant.job_vacancies.update');
        Route::delete('/applicant/job-vacancies/{jobVacancy}', [TalentAcquisitionController::class, 'destroyJobVacancy'])->name('applicant.job_vacancies.destroy');
        Route::patch('/applicant/{applicant}/status', [TalentAcquisitionController::class, 'updateApplicantStatus'])->name('applicant.status.update');
        Route::post('/applicant/{applicant}/assessment/upload-request', [TalentAcquisitionController::class, 'storeApplicantAssessmentUploadRequest'])->name('applicant.assessment.upload-request.store');
        Route::patch('/applicant/{applicant}/assessment/upload-request/revoke', [TalentAcquisitionController::class, 'revokeApplicantAssessmentUploadRequest'])->name('applicant.assessment.upload-request.revoke');
        Route::post('/applicant/{applicant}/technical-test/upload-request', [TalentAcquisitionController::class, 'storeApplicantTechnicalTestUploadRequest'])->name('applicant.technical-test.upload-request.store');
        Route::patch('/applicant/{applicant}/technical-test/upload-request/revoke', [TalentAcquisitionController::class, 'revokeApplicantTechnicalTestUploadRequest'])->name('applicant.technical-test.upload-request.revoke');
        Route::post('/applicant/{applicant}/assessment/hr-interview-score', [TalentAcquisitionController::class, 'storeApplicantHrInterviewScore'])->name('applicant.assessment.hr-interview-score.store');
        Route::post('/applicant/{applicant}/assessment/technical-test-score', [TalentAcquisitionController::class, 'storeApplicantTechnicalTestScore'])->name('applicant.assessment.technical-test-score.store');
        Route::post('/applicant/{applicant}/assessment/user-interview-score', [TalentAcquisitionController::class, 'storeApplicantUserInterviewScore'])->name('applicant.assessment.user-interview-score.store');
        Route::post('/applicant/{applicant}/assessment/final', [TalentAcquisitionController::class, 'storeApplicantFinalAssessment'])->name('applicant.assessment.final.store');
        Route::post('/applicant/{applicant}/assessment/{section}/notes', [TalentAcquisitionController::class, 'storeApplicantAssessmentNotes'])->where('section', 'technical_test|interview_user')->name('applicant.assessment.notes.store');
        Route::get('/applicant/{applicant}/assessment', [TalentAcquisitionController::class, 'showApplicantAssessment'])->name('applicant.assessment');
        Route::get('/applicant/{applicant}', [TalentAcquisitionController::class, 'showApplicant'])->name('applicant.show');
        Route::delete('/applicant/{applicant}', [TalentAcquisitionController::class, 'destroyApplicant'])->name('applicant.destroy');
    });

    Route::middleware('position.permission:view-business-email')
        ->prefix('business-email')
        ->name('business-email.')
        ->group(function (): void {
            Route::get('/', [MailController::class, 'index'])->name('index');
            Route::post('/select', [MailController::class, 'selectAccount'])->name('select');
            Route::post('/check', [MailController::class, 'checkEmail'])->name('check');
            Route::post('/login', [MailController::class, 'authenticate'])->name('login');
            Route::get('/inbox', [MailController::class, 'inbox'])->name('inbox');
            Route::get('/sent', [MailController::class, 'sent'])->name('sent');
            Route::post('/delete', [MailController::class, 'destroy'])->name('destroy');
            Route::post('/mark-all-read', [MailController::class, 'markAllAsRead'])->name('mark-all-read');
            Route::get('/compose', [MailController::class, 'compose'])->name('compose');
            Route::post('/send', [MailController::class, 'send'])->name('send');
            Route::get('/read/{uid}/attachments/{attachment}', [MailController::class, 'attachment'])->whereNumber('uid')->whereNumber('attachment')->name('attachment');
            Route::post('/read/{uid}/reply', [MailController::class, 'reply'])->whereNumber('uid')->name('reply');
            Route::get('/read/{uid?}', [MailController::class, 'read'])->whereNumber('uid')->name('read');
            Route::post('/logout', [MailController::class, 'logout'])->name('logout');
        });

    // Employee
    Route::middleware('position.permission:view-organization,view-employee-database')->group(function (): void {
        Route::get('/employee-data', [EmployeeDataController::class, 'index'])->name('employee_data');
        Route::get('/employee-data/datatable', [EmployeeDataController::class, 'datatable'])->name('employee_data.datatable');
        Route::patch('/employee-data/{employee}/event-project-admin', [EmployeeDataController::class, 'updateEventProjectAdmin'])->name('employee_data.event-project-admin.update');
        Route::get('/employee-data/authorize', [EmployeeDataController::class, 'authorization'])->name('employee_data.authorization');
        Route::get('/employee-data/authorize/datatable', [EmployeeDataController::class, 'authorizationDatatable'])->name('employee_data.authorization.datatable');
    });

    // Authorization
    Route::middleware('position.permission:view-authorization')->group(function (): void {
        Route::get('/authorization', [AuthorizationController::class, 'index'])->name('authorization');
        Route::get('/authorization/create', [AuthorizationController::class, 'create'])->name('authorization.create');
        Route::post('/authorization', [AuthorizationController::class, 'store'])->name('authorization.store');
        Route::get('/authorization/access-menus', [AuthorizationController::class, 'accessMenus'])->name('authorization.access-menus');
        Route::post('/authorization/position-permissions', [AuthorizationController::class, 'updatePositionPermissions'])->name('authorization.position-permissions.update');
        Route::get('/authorization/event-divisions', [AuthorizationController::class, 'eventDivisions'])->name('authorization.event-divisions');
        Route::post('/authorization/event-divisions', [AuthorizationController::class, 'updateEventDivisionAssignments'])->name('authorization.event-divisions.update');
        Route::post('/authorization/event-divisions/divisions', [AuthorizationController::class, 'storeEventDivision'])->name('authorization.event-divisions.divisions.store');
        Route::patch('/authorization/event-divisions/divisions/{eventDivision}', [AuthorizationController::class, 'updateEventDivision'])->name('authorization.event-divisions.divisions.update');
        Route::delete('/authorization/event-divisions/divisions/{eventDivision}', [AuthorizationController::class, 'destroyEventDivision'])->name('authorization.event-divisions.divisions.destroy');
        Route::get('/authorization/{employee}', [AuthorizationController::class, 'show'])->name('authorization.show');
        Route::get('/authorization/{employee}/edit', [AuthorizationController::class, 'edit'])->name('authorization.edit');
        Route::put('/authorization/{employee}', [AuthorizationController::class, 'update'])->name('authorization.update');
        Route::put('/authorization/{employee}/employee-data/{employeeDataStep}', [AuthorizationController::class, 'updateEmployeeData'])
            ->whereIn('employeeDataStep', EmployeeDataWizardService::HR_STEPS)
            ->name('authorization.employee-data.update');
        Route::post('/authorization/{employee}/employee-documents', [AuthorizationController::class, 'storeEmployeeDocument'])->name('authorization.employee-documents.store');
        Route::get('/authorization/{employee}/employee-documents/{employeeDocument}', [AuthorizationController::class, 'showEmployeeDocument'])->name('authorization.employee-documents.show');
        Route::delete('/authorization/{employee}/employee-documents/{employeeDocument}', [AuthorizationController::class, 'destroyEmployeeDocument'])->name('authorization.employee-documents.destroy');
        Route::delete('/authorization/{employee}', [AuthorizationController::class, 'destroy'])->name('authorization.destroy');

    });

    // Email Management
    Route::middleware('position.permission:view-email-management')
        ->prefix('email-management')
        ->name('email-management.')
        ->group(function (): void {
            Route::get('/', [EmailManagementController::class, 'index'])->name('index');
            Route::post('/accounts', [EmailManagementController::class, 'storeAccount'])->name('accounts.store');
            Route::patch('/accounts/{mailAccessAccount}', [EmailManagementController::class, 'updateAccount'])->name('accounts.update');
            Route::delete('/accounts/{mailAccessAccount}', [EmailManagementController::class, 'destroyAccount'])->name('accounts.destroy');
            Route::post('/takeovers', [EmailManagementController::class, 'storeTakeover'])->name('takeovers.store');
            Route::patch('/takeovers/{mailAccountTakeover}', [EmailManagementController::class, 'updateTakeover'])->name('takeovers.update');
            Route::patch('/takeovers/{mailAccountTakeover}/revoke', [EmailManagementController::class, 'revokeTakeover'])->name('takeovers.revoke');
            Route::delete('/takeovers/{mailAccountTakeover}', [EmailManagementController::class, 'destroyTakeover'])->name('takeovers.destroy');
        });

    // CMS
    Route::middleware('position.permission:view-cms')->prefix('cms')->name('cms.')->group(function (): void {
        Route::get('/', fn () => redirect()->route('cms.social-media-hub.index'))->name('index');
        Route::get('social-media-hub', [CmsSocialMediaHubController::class, 'index'])->name('social-media-hub.index');
        Route::post('social-media-hub/connections', [CmsSocialMediaConnectionController::class, 'store'])->name('social-media-hub.connections.store');
        Route::get('social-media-hub/connections/callback', [CmsSocialMediaConnectionController::class, 'callback'])->name('social-media-hub.connections.callback');
        Route::get('social-media-hub/connections/meta/callback', [CmsSocialMediaMetaConnectionController::class, 'callback'])->name('social-media-hub.connections.meta.callback');
        Route::get('social-media-hub/connections/meta/choose', [CmsSocialMediaMetaConnectionController::class, 'choose'])->name('social-media-hub.connections.meta.choose');
        Route::post('social-media-hub/connections/meta', [CmsSocialMediaMetaConnectionController::class, 'store'])->name('social-media-hub.connections.meta.store');
        Route::get('social-media-hub/{socialMediaAccount}/analytics', [CmsSocialMediaHubController::class, 'analytics'])->name('social-media-hub.analytics');
        Route::get('social-media-hub/{socialMediaAccount}/charts', [CmsSocialMediaHubController::class, 'charts'])->name('social-media-hub.charts');
        Route::get('social-media-posts', [CmsSocialMediaPostController::class, 'index'])->name('social-media-posts.index');
        Route::get('social-media-posts/create', [CmsSocialMediaPostController::class, 'create'])->name('social-media-posts.create');
        Route::post('social-media-posts', [CmsSocialMediaPostController::class, 'store'])->name('social-media-posts.store');
        Route::middleware('throttle:20,1')->group(function (): void {
            Route::post('social-media-posts/captions', [CmsSocialMediaCaptionController::class, 'store'])->name('social-media-posts.captions.store');
            Route::post('social-media-posts/captions/revise', [CmsSocialMediaCaptionController::class, 'revise'])->name('social-media-posts.captions.revise');
            Route::post('social-media-posts/images', [CmsSocialMediaImageController::class, 'store'])->name('social-media-posts.images.store');
            Route::post('social-media-posts/images/revise', [CmsSocialMediaImageController::class, 'revise'])->name('social-media-posts.images.revise');
        });
        Route::get('social-media-posts/{postId}/insights', [CmsSocialMediaPostController::class, 'insights'])
            ->where('postId', '[A-Za-z0-9_-]+')
            ->name('social-media-posts.insights');
        Route::patch('social-media-posts/{postId}', [CmsSocialMediaPostController::class, 'update'])
            ->where('postId', '[A-Za-z0-9_-]+')
            ->name('social-media-posts.update');
        Route::delete('social-media-posts/{postId}', [CmsSocialMediaPostController::class, 'destroy'])
            ->where('postId', '[A-Za-z0-9_-]+')
            ->name('social-media-posts.destroy');
        Route::get('social-media/datatable', [CmsSocialMediaController::class, 'datatable'])->name('social-media.datatable');
        Route::post('social-media/{socialMediaAccount}/disconnect', [CmsSocialMediaController::class, 'disconnect'])->name('social-media.disconnect');
        Route::post('social-media/{socialMediaAccount}/connect', [CmsSocialMediaConnectionController::class, 'reconnect'])->name('social-media.connect');
        Route::resource('social-media', CmsSocialMediaController::class)
            ->except(['show'])
            ->parameters(['social-media' => 'socialMediaAccount']);
    });

    // Settings
    Route::middleware('position.permission:view-settings')->prefix('settings')->name('settings.')->group(function (): void {
        Route::get('/', fn () => redirect()->route('settings.divisions.index'))->name('index');
        Route::get('companies/datatable', [SettingsCompanyController::class, 'datatable'])->name('companies.datatable');
        Route::get('divisions/datatable', [SettingsDivisionController::class, 'datatable'])->name('divisions.datatable');
        Route::get('positions/datatable', [SettingsPositionController::class, 'datatable'])->name('positions.datatable');
        Route::get('office-locations/datatable', [SettingsOfficeLocationController::class, 'datatable'])->name('office-locations.datatable');
        Route::get('attendance-rules/datatable', [SettingsAttendanceRuleController::class, 'datatable'])->name('attendance-rules.datatable');
        Route::resource('companies', SettingsCompanyController::class)->except(['show']);
        Route::resource('office-locations', SettingsOfficeLocationController::class)
            ->except(['show'])
            ->parameters(['office-locations' => 'officeLocation']);
        Route::resource('attendance-rules', SettingsAttendanceRuleController::class)
            ->except(['show'])
            ->parameters(['attendance-rules' => 'attendanceRule']);
        Route::resource('divisions', SettingsDivisionController::class)->except(['show']);
        Route::resource('positions', SettingsPositionController::class)->except(['show']);
    });

    // Agenda
    Route::get('/agenda', function () {
        return view('agenda');
    })->middleware('position.permission:view-meeting')->name('agenda');

    Route::middleware('position.permission:view-meeting')->group(function (): void {
        Route::get('/zoom-meeting', [HrMeetingController::class, 'staffIndex'])->name('zoom-meeting.index');
        Route::match(['get', 'post'], '/zoom-meeting/{hrMeeting}/join', [HrMeetingController::class, 'staffJoin'])->name('zoom-meeting.join');
        Route::get('/zoom-meeting/{hrMeeting}/details', [HrMeetingController::class, 'staffDetails'])->name('zoom-meeting.details');
        Route::put('/zoom-meeting/{hrMeeting}/tasks/{hrMeetingTask}', [HrMeetingController::class, 'updateStaffTask'])->name('zoom-meeting.tasks.update');
    });

    Route::middleware('position.permission:view-admin-attendance')->group(function (): void {
        Route::get('/hr-meetings', [HrMeetingController::class, 'index'])->name('hr-meetings.index');
        Route::get('/hr-meetings/datatable', [HrMeetingController::class, 'datatable'])->name('hr-meetings.datatable');
        Route::get('/hr-meetings/create', [HrMeetingController::class, 'create'])->name('hr-meetings.create');
        Route::post('/hr-meetings', [HrMeetingController::class, 'store'])->name('hr-meetings.store');
        Route::get('/hr-meetings/details/{hrMeeting?}', [HrMeetingController::class, 'show'])->name('hr-meetings.details');
        Route::get('/hr-meetings/update/{hrMeeting?}', [HrMeetingController::class, 'edit'])->name('hr-meetings.update');
        Route::post('/hr-meetings/{hrMeeting}/tasks', [HrMeetingController::class, 'storeTask'])->name('hr-meetings.tasks.store');
        Route::put('/hr-meetings/{hrMeeting}/tasks/{hrMeetingTask}', [HrMeetingController::class, 'updateTask'])->name('hr-meetings.tasks.update');
        Route::delete('/hr-meetings/{hrMeeting}/tasks/{hrMeetingTask}', [HrMeetingController::class, 'destroyTask'])->name('hr-meetings.tasks.destroy');
        Route::put('/hr-meetings/{hrMeeting}', [HrMeetingController::class, 'update'])->name('hr-meetings.update.save');
        Route::delete('/hr-meetings/{hrMeeting}', [HrMeetingController::class, 'destroy'])->name('hr-meetings.destroy');
    });

    // Attendance overview and daily attendance
    Route::view('/attendance/overview', 'staff_attendance.overview.index')
        ->middleware('position.permission:view-attendance')
        ->name('attendance');
    Route::get('/attendance/today', [AttendanceController::class, 'index'])
        ->middleware('position.permission:view-attendance')
        ->name('attendance.today');

    // Admin attendance routes
    Route::get('/admin-attendance/overview', [AdminAttendanceOverviewController::class, 'index'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.overview');
    Route::get('/admin-attendance/leave', [AdminAttendanceLeaveController::class, 'index'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.leave');
    Route::get('/admin-attendance/leave/pending-datatable', [AdminAttendanceLeaveController::class, 'pendingDatatable'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.leave.pending-datatable');
    Route::get('/admin-attendance/leave/approved-datatable', [AdminAttendanceLeaveController::class, 'approvedDatatable'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.leave.approved-datatable');
    Route::get('/admin-attendance/leave/detail/{uid}', [AdminAttendanceLeaveController::class, 'detail'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.leave.detail');
    Route::put('/admin-attendance/leave/detail/{uid}/approval', [AdminAttendanceLeaveController::class, 'updateApproval'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.leave.approval.update');
    Route::view('/admin-attendance/business-trip', 'admin_attendance.business_trip.index')
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.business-trip');
    Route::view('/admin-attendance/business-trip/detail', 'admin_attendance.business_trip.detail')
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.business-trip.detail');
    Route::get('/admin-attendance/overtime', [AdminAttendanceOvertimeController::class, 'index'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.overtime');
    Route::get('/admin-attendance/overtime/detail/{uid}', [AdminAttendanceOvertimeController::class, 'detail'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.overtime.detail');
    Route::patch('/admin-attendance/overtime/detail/{uid}/approval', [AdminAttendanceOvertimeController::class, 'updateApproval'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.overtime.approval');
    Route::get('/admin-attendance/recap-attendance/datatable', [AdminAttendanceRecapController::class, 'monthlyDatatable'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.recap.monthly-datatable');
    Route::get('/admin-attendance/recap-attendance', [AdminAttendanceRecapController::class, 'index'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.recap');
    Route::get('/admin-attendance/recap-attendance/{employee}/datatable', [AdminAttendanceRecapController::class, 'employeeDetailsDatatable'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.recap.detail-employees.datatable');
    Route::get('/admin-attendance/recap-attendance/{employee}', [AdminAttendanceRecapController::class, 'employeeDetails'])
        ->middleware('position.permission:view-admin-attendance')
        ->name('admin-attendance.recap.detail-employees');

    // PIC attendance routes
    Route::middleware('position.permission:view-pic-attendance')->group(function (): void {
        Route::get('/pic-attendance', [PicAttendanceController::class, 'index'])
            ->name('pic-attendance.attendance');
        Route::get('/pic-attendance/monthly-datatable', [PicAttendanceController::class, 'monthlyDatatable'])
            ->name('pic-attendance.attendance.monthly-datatable');
        Route::get('/pic-attendance/attendance/{employee}/datatable', [PicAttendanceController::class, 'employeeDetailsDatatable'])
            ->name('pic-attendance.attendance.detail-employees.datatable');
        Route::get('/pic-attendance/attendance/{employee}', [PicAttendanceController::class, 'employeeDetails'])
            ->name('pic-attendance.attendance.detail-employees');
        Route::get('/pic-attendance/leave', [PicAttendanceLeaveController::class, 'index'])
            ->name('pic-attendance.leave');
        Route::get('/pic-attendance/leave/pending-datatable', [PicAttendanceLeaveController::class, 'pendingDatatable'])
            ->name('pic-attendance.leave.pending-datatable');
        Route::get('/pic-attendance/leave/approved-datatable', [PicAttendanceLeaveController::class, 'approvedDatatable'])
            ->name('pic-attendance.leave.approved-datatable');
        Route::get('/pic-attendance/leave/detail/{uid}', [PicAttendanceLeaveController::class, 'detail'])
            ->name('pic-attendance.leave.detail');
        Route::put('/pic-attendance/leave/detail/{uid}/supervisor-review', [PicAttendanceLeaveController::class, 'updateSupervisorReview'])
            ->name('pic-attendance.leave.supervisor-review.update');
        Route::get('/pic-attendance/overtime', [PicAttendanceOvertimeController::class, 'index'])
            ->name('pic-attendance.overtime');
        Route::post('/pic-attendance/overtime', [PicAttendanceOvertimeController::class, 'store'])
            ->name('pic-attendance.overtime.store');
        Route::get('/pic-attendance/overtime/detail/{uid}', [PicAttendanceOvertimeController::class, 'detail'])
            ->name('pic-attendance.overtime.detail');
        Route::post('/pic-attendance/overtime/detail/{uid}/verify-session', [PicAttendanceOvertimeController::class, 'verifySession'])
            ->name('pic-attendance.overtime.verify-session');
        Route::put('/pic-attendance/overtime/detail/{attendanceOvertime}/tasks/{projectTask}', [PicAttendanceOvertimeController::class, 'updateTask'])
            ->name('pic-attendance.overtime.tasks.update');
        Route::get('/pic-attendance/task', [PicAttendanceTaskController::class, 'index'])
            ->name('pic-attendance.task');
        Route::get('/pic-attendance/task/datatable', [PicAttendanceTaskController::class, 'datatable'])
            ->name('pic-attendance.task.datatable');
    });

    // Director attendance routes
    Route::middleware('position.permission:view-director-attendance')->group(function (): void {
        Route::get('/director-attendance', [DirectorAttendanceController::class, 'index'])
            ->name('director-attendance.attendance');
        Route::get('/director-attendance/monthly-datatable', [DirectorAttendanceController::class, 'monthlyDatatable'])
            ->name('director-attendance.attendance.monthly-datatable');
        Route::get('/director-attendance/attendance/{employee}/datatable', [DirectorAttendanceController::class, 'employeeDetailsDatatable'])
            ->name('director-attendance.attendance.detail-employees.datatable');
        Route::get('/director-attendance/attendance/{employee}', [DirectorAttendanceController::class, 'employeeDetails'])
            ->name('director-attendance.attendance.detail-employees');
        Route::get('/director-attendance/overtime', [DirectorAttendanceOvertimeController::class, 'index'])
            ->name('director-attendance.overtime');
        Route::get('/director-attendance/overtime/detail/{uid}', [DirectorAttendanceOvertimeController::class, 'detail'])
            ->name('director-attendance.overtime.detail');
        Route::patch('/director-attendance/overtime/detail/{uid}/approval', [DirectorAttendanceOvertimeController::class, 'updateApproval'])
            ->name('director-attendance.overtime.approval');
        Route::get('/director-attendance/task', [DirectorAttendanceTaskController::class, 'index'])
            ->name('director-attendance.task');
        Route::get('/director-attendance/task/datatable', [DirectorAttendanceTaskController::class, 'datatable'])
            ->name('director-attendance.task.datatable');
    });

    // Attendance check-in and check-out
    Route::resource('attendance', AttendanceController::class)
        ->only(['store', 'update'])
        ->middleware('position.permission:view-attendance');

    // Attendance support routes
    Route::middleware('position.permission:view-attendance')->group(function (): void {
        Route::get('/attendance/current-ip', [AttendanceController::class, 'currentIp'])->name('attendance.current-ip');
        Route::post('/attendance/exceptions', [AttendanceController::class, 'storeException'])->name('attendance.exceptions.store');
    });
    Route::middleware('position.permission:view-timesheet-reporting')->group(function (): void {
        Route::get('/attendance/reports', [AttendanceReportController::class, 'index'])->name('attendance.reports');
        Route::get('/attendance/reports/datatable', [AttendanceReportController::class, 'datatable'])->name('attendance.reports.datatable');
        Route::get('/attendance/reports/export', [AttendanceReportController::class, 'exportReport'])->name('attendance.reports.export');
    });

    // Attendance leave request routes
    Route::middleware('position.permission:view-attendance')->group(function (): void {
        Route::get('/attendance/leave-requests', [AttendanceLeaveRequestController::class, 'index'])->name('attendance.leave-requests');
        Route::get('/attendance/leave-requests/cards', [AttendanceLeaveRequestController::class, 'cards'])->name('attendance.leave-requests.cards');
        Route::post('/attendance/leave-requests/upload-image', [AttendanceLeaveRequestController::class, 'uploadImage'])->name('attendance.leave-requests.upload-image');
        Route::post('/attendance/leave-requests/delete-uploaded-image', [AttendanceLeaveRequestController::class, 'deleteUploadedImage'])->name('attendance.leave-requests.delete-uploaded-image');
        Route::post('/attendance/leave-requests', [AttendanceLeaveRequestController::class, 'store'])->name('attendance.leave-requests.store');
        Route::put('/attendance/leave-requests/{leaveRequest}', [AttendanceLeaveRequestController::class, 'update'])->name('attendance.leave-requests.update');
        Route::delete('/attendance/leave-requests/{leaveRequest}', [AttendanceLeaveRequestController::class, 'destroy'])->name('attendance.leave-requests.destroy');
    });

    // Attendance overtime routes
    Route::middleware('position.permission:view-attendance')->group(function (): void {
        Route::get('/attendance/overtimes/datatable', [AttendanceOvertimeController::class, 'datatable'])->name('attendance.overtimes.datatable');
        Route::get('/attendance/overtimes', [AttendanceOvertimeController::class, 'index'])->name('attendance.overtimes');
        Route::post('/attendance/overtimes', [AttendanceOvertimeController::class, 'store'])->name('attendance.overtimes.store');
        Route::get('/attendance/overtimes/{attendanceOvertime}/data', [AttendanceOvertimeController::class, 'show'])->name('attendance.overtimes.show');
        Route::post('/attendance/overtimes/{attendanceOvertime}/tasks', [AttendanceOvertimeController::class, 'storeTask'])->name('attendance.overtimes.tasks.store');
        Route::put('/attendance/overtimes/{attendanceOvertime}/tasks/{projectTask}', [AttendanceOvertimeController::class, 'updateTask'])->name('attendance.overtimes.tasks.update');
        Route::delete('/attendance/overtimes/{attendanceOvertime}/tasks/{projectTask}', [AttendanceOvertimeController::class, 'destroyTask'])->name('attendance.overtimes.tasks.destroy');
        Route::get('/attendance/overtimes/{attendanceOvertime}', [AttendanceOvertimeController::class, 'detail'])->name('attendance.overtimes.detail');
        Route::put('/attendance/overtimes/{attendanceOvertime}', [AttendanceOvertimeController::class, 'update'])->name('attendance.overtimes.update');
        Route::delete('/attendance/overtimes/{attendanceOvertime}', [AttendanceOvertimeController::class, 'destroy'])->name('attendance.overtimes.destroy');
    });

    // Attendance business trip routes
    Route::middleware('position.permission:view-attendance')->group(function (): void {
        Route::get('/attendance/business-trips/provinces', [AttendanceBusinessTripController::class, 'provinces'])->name('attendance.business-trips.provinces');
        Route::get('/attendance/business-trips/regencies/{provinceCode}', [AttendanceBusinessTripController::class, 'regencies'])->name('attendance.business-trips.regencies');
        Route::get('/attendance/business-trips/{businessTrip}/cash-advances/create', [AttendanceBusinessTripCashAdvanceController::class, 'create'])->name('attendance.business-trips.cash-advances.create');
        Route::post('/attendance/business-trips/{businessTrip}/cash-advances', [AttendanceBusinessTripCashAdvanceController::class, 'store'])->name('attendance.business-trips.cash-advances.store');
        Route::get('/attendance/business-trips/{businessTrip}/reimbursements/create', [AttendanceBusinessTripReimbursementController::class, 'create'])->name('attendance.business-trips.reimbursements.create');
        Route::post('/attendance/business-trips/{businessTrip}/reimbursements', [AttendanceBusinessTripReimbursementController::class, 'store'])->name('attendance.business-trips.reimbursements.store');
        Route::resource('attendance/business-trips', AttendanceBusinessTripController::class)
            ->only(['index', 'create', 'store', 'show'])
            ->names([
                'index' => 'attendance.business-trips',
                'create' => 'attendance.business-trips.create',
                'store' => 'attendance.business-trips.store',
                'show' => 'attendance.business-trips.show',
            ]);
    });

    // Error page
    Route::get('/error-503', function () {
        return view('error_code.maintance');
    })->name('error_code');

    // Logout
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');
});
