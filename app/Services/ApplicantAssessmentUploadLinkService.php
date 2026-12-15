<?php

namespace App\Services;

use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\ApplicantUploadRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApplicantAssessmentUploadLinkService
{
    public function __construct(private ApplicantUploadedDocumentRemover $documentRemover) {}

    /**
     * Replaces the active link. The previously uploaded file is deleted so the new link accepts an upload again.
     *
     * @return array{uploadRequest: ApplicantUploadRequest, url: string, removedDocumentCount: int}
     */
    public function create(Applicant $applicant, ?User $creator): array
    {
        [$uploadRequest, $removedDocumentCount] = DB::transaction(function () use ($applicant, $creator): array {
            $applicant->uploadRequests()
                ->whereNull('used_at')
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => now(),
                    'updated_at' => now(),
                ]);

            $removedDocumentCount = $this->removeUploadedDocument($applicant);

            $uploadRequest = $applicant->uploadRequests()->create([
                'expires_at' => now()->addDays((int) config('assessment_test_upload.expires_in_days', 7)),
                'created_by' => $creator?->id,
            ]);

            return [$uploadRequest, $removedDocumentCount];
        });

        return [
            'uploadRequest' => $uploadRequest,
            'url' => $this->urlFor($applicant, $uploadRequest),
            'removedDocumentCount' => $removedDocumentCount,
        ];
    }

    public function latestUsableRequest(Applicant $applicant): ?ApplicantUploadRequest
    {
        return $applicant->uploadRequests()
            ->whereNull('used_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->latest()
            ->first();
    }

    /**
     * Revokes the active link and deletes the file uploaded for it.
     *
     * @return int|null the number of deleted documents, or null when there is no active link
     */
    public function revokeLatestUsableRequest(Applicant $applicant): ?int
    {
        $uploadRequest = $this->latestUsableRequest($applicant);

        if (! $uploadRequest instanceof ApplicantUploadRequest) {
            return null;
        }

        return DB::transaction(function () use ($applicant, $uploadRequest): int {
            $uploadRequest->forceFill([
                'revoked_at' => now(),
            ])->save();

            return $this->removeUploadedDocument($applicant);
        });
    }

    public function urlFor(Applicant $applicant, ApplicantUploadRequest $uploadRequest): string
    {
        return rtrim($this->baseUrlFor($applicant), '/')
            .'/'.$applicant->getKey()
            .'/upload-file/verify-applicant?token='.$uploadRequest->linkToken();
    }

    public function assessmentFileUrlFor(Applicant $applicant): string
    {
        return rtrim($this->baseUrlFor($applicant), '/')
            .'/'.$applicant->getKey()
            .'/assessment-file';
    }

    public function assessmentFileDownloadUrlFor(Applicant $applicant): string
    {
        return $this->assessmentFileUrlFor($applicant).'?download=1';
    }

    private function removeUploadedDocument(Applicant $applicant): int
    {
        return $this->documentRemover->remove(
            $applicant,
            ApplicantDocument::TYPE_ASSESSMENT_TEST,
            'assessment_test_uploads',
        );
    }

    private function baseUrlFor(Applicant $applicant): string
    {
        $brandKey = $this->brandKeyFor($applicant);

        return (string) config(
            "assessment_test_upload.brand_base_urls.{$brandKey}",
            config('assessment_test_upload.brand_base_urls.rnb'),
        );
    }

    private function brandKeyFor(Applicant $applicant): string
    {
        $brandKey = Str::lower(trim((string) $applicant->brand_key));
        $baseUrls = (array) config('assessment_test_upload.brand_base_urls', []);

        if ($brandKey !== '' && array_key_exists($brandKey, $baseUrls)) {
            return $brandKey;
        }

        return (string) config('assessment_test_upload.default_brand', 'rnb');
    }
}
