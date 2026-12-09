<?php

namespace Tests\Feature;

use App\Mail\ApplicantStatusMail;
use App\Models\Applicant;
use App\Models\ApplicantStatus;
use App\Models\Employee;
use App\Models\EmployeeDeployment;
use App\Models\EmployeeProfile;
use App\Models\JobVacancy;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use App\Support\CareerBrand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ApplicantStatusMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_updating_applicant_status_sends_email_branded_for_the_applicants_company(): void
    {
        Mail::fake();

        $jobVacancy = JobVacancy::query()->create([
            'name' => 'Backend Engineer',
            'status' => JobVacancy::STATUS_ACTIVE,
        ]);

        $submittedStatus = ApplicantStatus::query()->where('value', ApplicantStatus::VALUE_SUBMITTED)->firstOrFail();
        $hrInterviewStatus = ApplicantStatus::query()->where('value', ApplicantStatus::VALUE_HR_INTERVIEW)->firstOrFail();

        $applicant = Applicant::query()->create([
            'job_vacancy_id' => $jobVacancy->id,
            'applicant_status_id' => $submittedStatus->id,
            'full_name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'brand_key' => 'tms',
        ]);

        $this->actingAs($this->createSuperuser())
            ->patch(route('applicant.status.update', $applicant), [
                'applicant_status_id' => $hrInterviewStatus->id,
            ])
            ->assertRedirect();

        $this->assertSame($hrInterviewStatus->id, $applicant->refresh()->applicant_status_id);

        Mail::assertSent(ApplicantStatusMail::class, function (ApplicantStatusMail $mail) use ($applicant, $hrInterviewStatus): bool {
            return $mail->hasTo('jane@example.com')
                && $mail->applicant->is($applicant)
                && $mail->applicant->applicant_status_id === $hrInterviewStatus->id
                && $mail->brand['key'] === 'tms'
                && $mail->brand['name'] === 'TMS'
                && $mail->mailer === 'tms';
        });
    }

    public function test_null_brand_key_falls_back_to_rnb_branding(): void
    {
        config(['career_brands.default_brand' => 'tms']);

        Mail::fake();

        $jobVacancy = JobVacancy::query()->create([
            'name' => 'Backend Engineer',
            'status' => JobVacancy::STATUS_ACTIVE,
        ]);

        $status = ApplicantStatus::query()->where('value', ApplicantStatus::VALUE_SUBMITTED)->firstOrFail();

        $applicant = Applicant::query()->create([
            'job_vacancy_id' => $jobVacancy->id,
            'applicant_status_id' => $status->id,
            'full_name' => 'John Doe',
            'email' => 'john@example.com',
            'brand_key' => null,
        ]);

        $this->actingAs($this->createSuperuser())
            ->patch(route('applicant.status.update', $applicant), [
                'applicant_status_id' => $status->id,
            ])
            ->assertRedirect();

        Mail::assertSent(ApplicantStatusMail::class, fn (ApplicantStatusMail $mail): bool => $mail->brand['key'] === 'rnb'
            && $mail->brand['name'] === 'RNB Management'
            && $mail->mailer === 'rnb');
    }

    public function test_status_update_is_not_blocked_when_applicant_has_no_email(): void
    {
        Mail::fake();

        $jobVacancy = JobVacancy::query()->create([
            'name' => 'Backend Engineer',
            'status' => JobVacancy::STATUS_ACTIVE,
        ]);

        $status = ApplicantStatus::query()->where('value', ApplicantStatus::VALUE_SUBMITTED)->firstOrFail();

        $applicant = Applicant::query()->create([
            'job_vacancy_id' => $jobVacancy->id,
            'applicant_status_id' => $status->id,
            'full_name' => 'No Email Applicant',
            'email' => null,
            'brand_key' => null,
        ]);

        $this->actingAs($this->createSuperuser())
            ->patch(route('applicant.status.update', $applicant), [
                'applicant_status_id' => $status->id,
            ])
            ->assertRedirect();

        Mail::assertNothingSent();
    }

    public function test_status_email_shows_utc_submit_time_from_careers_in_wib(): void
    {
        $jobVacancy = JobVacancy::query()->create([
            'name' => 'Administrasi',
            'status' => JobVacancy::STATUS_ACTIVE,
        ]);

        $status = ApplicantStatus::query()->where('value', ApplicantStatus::VALUE_SUBMITTED)->firstOrFail();

        $applicant = Applicant::query()->create([
            'job_vacancy_id' => $jobVacancy->id,
            'applicant_status_id' => $status->id,
            'full_name' => 'Careers Applicant',
            'email' => 'careers@example.com',
            'brand_key' => 'rnb',
        ]);

        // The careers app stores created_at in UTC: 08:31 WIB is saved as 01:31.
        Applicant::query()->whereKey($applicant->getKey())->update(['created_at' => '2026-11-24 01:31:18']);

        $mail = new ApplicantStatusMail($applicant->refresh(), CareerBrand::brand('rnb'));

        $mail->assertSeeInHtml('24 November 2026, 08:31 WIB');
        $mail->assertDontSeeInHtml('01:31 WIB');
    }

    public function test_status_update_skips_email_when_applicant_status_notifications_are_disabled(): void
    {
        config(['mail.applicant_status_notifications' => false]);

        Mail::fake();

        $jobVacancy = JobVacancy::query()->create([
            'name' => 'Backend Engineer',
            'status' => JobVacancy::STATUS_ACTIVE,
        ]);

        $submittedStatus = ApplicantStatus::query()->where('value', ApplicantStatus::VALUE_SUBMITTED)->firstOrFail();
        $hrInterviewStatus = ApplicantStatus::query()->where('value', ApplicantStatus::VALUE_HR_INTERVIEW)->firstOrFail();

        $applicant = Applicant::query()->create([
            'job_vacancy_id' => $jobVacancy->id,
            'applicant_status_id' => $submittedStatus->id,
            'full_name' => 'Demo Applicant',
            'email' => 'demo@example.com',
            'brand_key' => 'tms',
        ]);

        $this->actingAs($this->createSuperuser())
            ->patchJson(route('applicant.status.update', $applicant), [
                'applicant_status_id' => $hrInterviewStatus->id,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'mail_sent' => true,
            ]);

        $this->assertSame($hrInterviewStatus->id, $applicant->refresh()->applicant_status_id);

        Mail::assertNothingSent();
    }

    private function createSuperuser(): User
    {
        $user = User::query()->create([
            'email' => uniqid().'@example.test',
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);

        $role = Role::query()->firstOrCreate([
            'name' => 'Staff',
            'guard_name' => 'web',
        ]);

        $user->assignRole($role);
        $position = Position::query()->create(['name' => 'Super Administrator']);
        $employee = Employee::query()->create([
            'user_id' => $user->id,
            'status' => 'Active',
        ]);
        EmployeeProfile::query()->create([
            'employee_id' => $employee->id,
            'name' => 'Super Administrator',
        ]);
        EmployeeDeployment::query()->create([
            'employee_id' => $employee->id,
            'current_position_id' => $position->id,
            'status' => 'Active',
        ]);

        return $user;
    }
}
