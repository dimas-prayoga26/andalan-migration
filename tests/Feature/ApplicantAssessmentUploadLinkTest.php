<?php

namespace Tests\Feature;

use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\ApplicantStatus;
use App\Models\ApplicantUploadRequest;
use App\Models\JobVacancy;
use App\Models\User;
use App\Services\ApplicantAssessmentUploadLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ApplicantAssessmentUploadLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_assessment_upload_requests_are_stored_in_the_renamed_table(): void
    {
        $this->assertTrue(Schema::hasTable('applicant_assessment_test_upload_requests'));
        $this->assertFalse(Schema::hasTable('applicant_upload_requests'));
        $this->assertSame('applicant_assessment_test_upload_requests', (new ApplicantUploadRequest)->getTable());

        $applicant = Applicant::query()->create([
            'job_vacancy_id' => JobVacancy::query()->create(['name' => 'Web Developer', 'status' => JobVacancy::STATUS_ACTIVE])->id,
            'applicant_status_id' => ApplicantStatus::query()->where('value', ApplicantStatus::VALUE_HR_INTERVIEW)->value('id'),
            'full_name' => 'Assessment Candidate',
            'email' => 'assessment.candidate@example.test',
            'brand_key' => 'rnb',
        ]);
        $service = app(ApplicantAssessmentUploadLinkService::class);
        $uploadRequest = $service->create($applicant, null)['uploadRequest'];

        $this->assertDatabaseHas('applicant_assessment_test_upload_requests', ['id' => $uploadRequest->id]);
        $this->assertTrue($uploadRequest->is($service->latestUsableRequest($applicant)));

        $document = ApplicantDocument::query()->create([
            'applicant_id' => $applicant->id,
            'applicant_upload_request_id' => $uploadRequest->id,
            'document_type' => ApplicantDocument::TYPE_ASSESSMENT_TEST,
            'file_path' => 'uploaded-images/assessment.png',
        ]);

        $this->assertTrue($document->uploadRequest->is($uploadRequest));
    }

    public function test_service_builds_brand_specific_assessment_upload_link(): void
    {
        $applicant = new Applicant([
            'brand_key' => 'niskala',
        ]);
        $applicant->id = '11111111-1111-8111-8111-111111111111';

        $service = app(ApplicantAssessmentUploadLinkService::class);
        $uploadRequest = new ApplicantUploadRequest;
        $uploadRequest->id = '22222222-2222-8222-8222-222222222222';
        $url = $service->urlFor($applicant, $uploadRequest);
        $assessmentFileUrl = $service->assessmentFileUrlFor($applicant);

        $this->assertSame(
            'https://assessment-test.coffeeniskala.com/'.$applicant->id.'/upload-file/verify-applicant?token='.$uploadRequest->linkToken(),
            $url,
        );
        $this->assertSame(
            'https://assessment-test.coffeeniskala.com/'.$applicant->id.'/assessment-file',
            $assessmentFileUrl,
        );
        $this->assertSame(
            'https://assessment-test.coffeeniskala.com/'.$applicant->id.'/assessment-file?download=1',
            $service->assessmentFileDownloadUrlFor($applicant),
        );
        $this->assertNull(config('assessment_upload'));
        $this->assertSame(7, config('assessment_test_upload.expires_in_days'));
    }

    public function test_assessment_document_detects_previewable_file_types(): void
    {
        $pdf = new ApplicantDocument(['file_path' => 'uploaded-images/abc.pdf', 'original_name' => 'Hasil.pdf', 'mime_type' => 'application/pdf']);
        $image = new ApplicantDocument(['file_path' => 'uploaded-images/abc.png', 'original_name' => 'Hasil.PNG', 'mime_type' => null]);
        $word = new ApplicantDocument([
            'file_path' => 'uploaded-images/abc.docx',
            'original_name' => null,
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ]);

        $this->assertTrue($pdf->isPdf());
        $this->assertFalse($pdf->isImage());
        $this->assertSame('Hasil.pdf', $pdf->displayName());

        $this->assertTrue($image->isImage());
        $this->assertFalse($image->isPdf());
        $this->assertSame('png', $image->fileExtension());

        $this->assertFalse($word->isImage());
        $this->assertFalse($word->isPdf());
        $this->assertSame('abc.docx', $word->displayName());
    }

    public function test_assessment_page_previews_and_offers_download_for_uploaded_pdf(): void
    {
        $applicant = $this->createApplicantWithAssessmentDocument('1001131098.pdf', 'application/pdf');

        $this->actingAs(User::factory()->superAdministrator()->create())
            ->get(route('applicant.assessment', $applicant))
            ->assertOk()
            ->assertSee('Hasil assessment sudah diupload')
            ->assertSee('1001131098.pdf')
            ->assertSee('<iframe src="https://assessment-test.rnb.co.id/'.$applicant->id.'/assessment-file"', false)
            ->assertSee('Lihat File')
            ->assertSee('href="https://assessment-test.rnb.co.id/'.$applicant->id.'/assessment-file?download=1"', false)
            ->assertDontSee('<img src="https://assessment-test.rnb.co.id/'.$applicant->id.'/assessment-file"', false);
    }

    public function test_assessment_page_previews_uploaded_image(): void
    {
        $applicant = $this->createApplicantWithAssessmentDocument('hasil.jpg', 'image/jpeg');

        $this->actingAs(User::factory()->superAdministrator()->create())
            ->get(route('applicant.assessment', $applicant))
            ->assertOk()
            ->assertSee('<img src="https://assessment-test.rnb.co.id/'.$applicant->id.'/assessment-file"', false)
            ->assertSee('Lihat File')
            ->assertSee('assessment-file?download=1', false);
    }

    public function test_assessment_page_only_offers_download_for_non_previewable_document(): void
    {
        $applicant = $this->createApplicantWithAssessmentDocument(
            'hasil.docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        );

        $this->actingAs(User::factory()->superAdministrator()->create())
            ->get(route('applicant.assessment', $applicant))
            ->assertOk()
            ->assertSee('hasil.docx')
            ->assertSee('bi-file-earmark-word', false)
            ->assertSee('tidak bisa dipreview di browser')
            ->assertSee('assessment-file?download=1', false)
            ->assertDontSee('Lihat File')
            ->assertDontSee('<iframe src="https://assessment-test.rnb.co.id/'.$applicant->id.'/assessment-file"', false);
    }

    public function test_assessment_upload_link_generation_is_wired_to_route_view_and_request_table(): void
    {
        $routes = File::get(base_path('routes/web.php'));
        $controller = File::get(app_path('Http/Controllers/TalentAcquisitionController.php'));
        $service = File::get(app_path('Services/ApplicantAssessmentUploadLinkService.php'));
        $view = File::get(resource_path('views/applicant_data/assessment.blade.php'));

        $this->assertStringContainsString('applicant.assessment.upload-request.store', $routes);
        $this->assertStringContainsString('applicant.assessment.upload-request.revoke', $routes);
        $this->assertStringContainsString('storeApplicantAssessmentUploadRequest', $controller);
        $this->assertStringContainsString('revokeApplicantAssessmentUploadRequest', $controller);
        $this->assertStringContainsString('ApplicantAssessmentUploadLinkService', $controller);
        $this->assertStringContainsString('ApplicantDocument::TYPE_ASSESSMENT_TEST', $controller);
        $this->assertStringContainsString('assessmentFileUrlFor', $service);
        $this->assertStringContainsString('revokeLatestUsableRequest', $service);
        $this->assertStringContainsString("'revoked_at' => now()", $service);
        $this->assertStringContainsString('$uploadRequest->linkToken()', $service);
        $this->assertStringContainsString('Generate Link Upload', $view);
        $this->assertStringContainsString('Revoke Link', $view);
        $this->assertStringContainsString("@method('PATCH')", $view);
        $this->assertStringContainsString('assessmentUploadUrl', $view);
        $this->assertStringContainsString('assessmentFileUrl', $view);
        $this->assertStringContainsString('Sudah Upload', $view);
    }

    public function test_generating_again_creates_a_different_link_and_deletes_only_the_old_assessment_file(): void
    {
        Storage::fake('assessment_test_uploads');
        config(['filesystems.disks.assessment_test_uploads.root' => 'configured']);
        $applicant = $this->createApplicantWithAssessmentDocument('hasil.pdf', 'application/pdf');
        $otherApplicant = $this->createApplicantWithAssessmentDocument('other.pdf', 'application/pdf');
        $technicalDocument = ApplicantDocument::query()->create([
            'applicant_id' => $applicant->id,
            'document_type' => ApplicantDocument::TYPE_TECHNICAL_TEST,
            'file_path' => 'uploaded-technical-tests/technical.pdf',
        ]);
        Storage::disk('assessment_test_uploads')->put('uploaded-images/hasil.pdf', 'old');
        Storage::disk('assessment_test_uploads')->put('uploaded-images/other.pdf', 'other');
        $firstLink = app(ApplicantAssessmentUploadLinkService::class)->create($otherApplicant, null);

        $this->actingAs(User::factory()->superAdministrator()->create())
            ->post(route('applicant.assessment.upload-request.store', $applicant))
            ->assertSessionHas('status', 'Link upload assessment baru berhasil dibuat dan file lama sudah dihapus.');
        $firstUrl = session('assessment_upload_url');
        $firstRequest = $applicant->uploadRequests()->sole();

        $this->post(route('applicant.assessment.upload-request.store', $applicant))
            ->assertSessionHas('status', 'Link upload assessment berhasil dibuat.');
        $secondUrl = session('assessment_upload_url');

        $this->assertNotSame($firstUrl, $secondUrl);
        $this->assertNotNull($firstRequest->refresh()->revoked_at);
        $this->assertNull($firstLink['uploadRequest']->refresh()->revoked_at);
        $this->assertDatabaseMissing('applicant_documents', ['applicant_id' => $applicant->id, 'document_type' => ApplicantDocument::TYPE_ASSESSMENT_TEST]);
        $this->assertModelExists($technicalDocument);
        Storage::disk('assessment_test_uploads')->assertMissing('uploaded-images/hasil.pdf');
        $this->assertSame(1, $firstLink['removedDocumentCount']);
    }

    public function test_link_token_matches_the_stored_hash_and_is_offered_for_copying(): void
    {
        $applicant = $this->createApplicantWithAssessmentDocument('hasil.pdf', 'application/pdf');
        $link = app(ApplicantAssessmentUploadLinkService::class)->create($applicant, null);
        parse_str((string) parse_url($link['url'], PHP_URL_QUERY), $query);

        $this->assertSame($link['uploadRequest']->token_hash, hash('sha256', $query['token']));
        $this->assertTrue($link['uploadRequest']->fresh()->hasLinkToken());

        $this->actingAs(User::factory()->superAdministrator()->create())
            ->get(route('applicant.assessment', $applicant))
            ->assertOk()
            ->assertSee('data-copy-value="'.$link['url'].'"', false);
    }

    public function test_link_created_before_tokens_is_not_offered_for_copying(): void
    {
        $applicant = $this->createApplicantWithAssessmentDocument('hasil.pdf', 'application/pdf');
        $applicant->uploadRequests()->create([
            'token_hash' => hash('sha256', 'legacy-random-token'),
            'expires_at' => now()->addDays(7),
        ]);

        $this->actingAs(User::factory()->superAdministrator()->create())
            ->get(route('applicant.assessment', $applicant))
            ->assertOk()
            ->assertSee('Revoke Link')
            ->assertDontSee('data-copy-value=', false);
    }

    public function test_revoking_a_link_deletes_the_uploaded_file_and_resets_the_status(): void
    {
        Storage::fake('assessment_test_uploads');
        config(['filesystems.disks.assessment_test_uploads.root' => 'configured']);
        $applicant = $this->createApplicantWithAssessmentDocument('hasil.pdf', 'application/pdf');
        Storage::disk('assessment_test_uploads')->put('uploaded-images/hasil.pdf', 'content');
        $applicant->uploadRequests()->create(['expires_at' => now()->addDays(7)]);

        $this->actingAs(User::factory()->superAdministrator()->create())
            ->patch(route('applicant.assessment.upload-request.revoke', $applicant))
            ->assertSessionHas('status', 'Link upload assessment berhasil direvoke dan file yang sudah diupload dihapus.');

        $this->assertSame(0, $applicant->documents()->count());
        Storage::disk('assessment_test_uploads')->assertMissing('uploaded-images/hasil.pdf');
        $this->get(route('applicant.assessment', $applicant))
            ->assertOk()
            ->assertSee('Belum Upload')
            ->assertDontSee('Sudah Upload')
            ->assertDontSee('hasil.pdf');
    }

    public function test_revoking_without_an_active_link_keeps_the_uploaded_file(): void
    {
        Storage::fake('assessment_test_uploads');
        config(['filesystems.disks.assessment_test_uploads.root' => 'configured']);
        $applicant = $this->createApplicantWithAssessmentDocument('hasil.pdf', 'application/pdf');
        Storage::disk('assessment_test_uploads')->put('uploaded-images/hasil.pdf', 'content');

        $this->actingAs(User::factory()->superAdministrator()->create())
            ->patch(route('applicant.assessment.upload-request.revoke', $applicant))
            ->assertSessionHas('error', 'Tidak ada link upload assessment aktif untuk direvoke.');

        $this->assertSame(1, $applicant->documents()->count());
        Storage::disk('assessment_test_uploads')->assertExists('uploaded-images/hasil.pdf');
    }

    public function test_unconfigured_upload_disk_is_logged_and_does_not_block_a_new_link(): void
    {
        Log::spy();
        config(['filesystems.disks.assessment_test_uploads.root' => null]);
        $applicant = $this->createApplicantWithAssessmentDocument('hasil.pdf', 'application/pdf');

        $link = app(ApplicantAssessmentUploadLinkService::class)->create($applicant, null);

        $this->assertTrue($link['uploadRequest']->isUsable());
        $this->assertSame(0, $applicant->documents()->count());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => $context['file_paths'] === ['uploaded-images/hasil.pdf'])
            ->once();
    }

    public function test_generate_and_revoke_ask_for_confirmation_only_when_a_file_exists(): void
    {
        $applicant = $this->createApplicantWithAssessmentDocument('hasil.pdf', 'application/pdf');
        $applicant->uploadRequests()->create(['expires_at' => now()->addDays(7)]);
        $superAdministrator = User::factory()->superAdministrator()->create();

        $this->actingAs($superAdministrator)
            ->get(route('applicant.assessment', $applicant))
            ->assertSee('data-confirm-delete-file="hasil.pdf" data-confirm-title="Buat Link Baru?"', false)
            ->assertSee('data-confirm-delete-file="hasil.pdf" data-confirm-title="Revoke Link?"', false);

        $applicant->documents()->delete();

        $this->actingAs($superAdministrator)
            ->get(route('applicant.assessment', $applicant))
            ->assertSee('Revoke Link')
            ->assertDontSee('data-confirm-delete-file="', false);
    }

    private function createApplicantWithAssessmentDocument(string $originalName, string $mimeType): Applicant
    {
        $applicant = Applicant::query()->create([
            'job_vacancy_id' => JobVacancy::query()->create(['name' => 'Graphic Designer', 'status' => JobVacancy::STATUS_ACTIVE])->id,
            'applicant_status_id' => ApplicantStatus::query()->where('value', ApplicantStatus::VALUE_HR_INTERVIEW)->value('id'),
            'full_name' => 'Assessment Candidate',
            'email' => 'assessment.candidate@example.test',
            'brand_key' => 'rnb',
        ]);

        ApplicantDocument::query()->create([
            'applicant_id' => $applicant->id,
            'document_type' => ApplicantDocument::TYPE_ASSESSMENT_TEST,
            'file_path' => 'uploaded-images/'.$originalName,
            'original_name' => $originalName,
            'mime_type' => $mimeType,
        ]);

        return $applicant;
    }
}
