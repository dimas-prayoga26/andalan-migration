<?php

namespace App\Services;

use App\Models\Applicant;
use App\Models\ApplicantDocument;
use App\Models\ApplicantTechnicalTestUploadRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Upload links for technical test results, served by the Hasil-technical-test project
 * on technical-test.{brand}. Kept separate from the assessment test upload flow.
 */
class ApplicantTechnicalTestUploadLinkService
{
    public function __construct(private ApplicantUploadedDocumentRemover $documentRemover) {}

    /**
     * Replaces the active link. The previously uploaded file is deleted so the new link accepts an upload again.
     *
     * @return array{uploadRequest: ApplicantTechnicalTestUploadRequest, url: string, removedDocumentCount: int}
     */
    public function create(Applicant $applicant, ?User $creator): array
    {
        [$uploadRequest, $removedDocumentCount] = DB::transaction(function () use ($applicant, $creator): array {
            $applicant->technicalTestUploadRequests()
                ->whereNull('used_at')
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => now(),
                    'updated_at' => now(),
                ]);

            $removedDocumentCount = $this->removeUploadedDocument($applicant);

            $uploadRequest = $applicant->technicalTestUploadRequests()->create([
                'expires_at' => now()->addDays((int) config('technical_test_upload.expires_in_days', 7)),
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

    public function latestUsableRequest(Applicant $applicant): ?ApplicantTechnicalTestUploadRequest
    {
        return $applicant->technicalTestUploadRequests()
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

        if (! $uploadRequest instanceof ApplicantTechnicalTestUploadRequest) {
            return null;
        }

        return DB::transaction(function () use ($applicant, $uploadRequest): int {
            $uploadRequest->forceFill([
                'revoked_at' => now(),
            ])->save();

            return $this->removeUploadedDocument($applicant);
        });
    }

    public function urlFor(Applicant $applicant, ApplicantTechnicalTestUploadRequest $uploadRequest): string
    {
        return rtrim($this->baseUrlFor($applicant), '/')
            .'/'.$applicant->getKey()
            .'/upload-file/verify-applicant?token='.$uploadRequest->linkToken();
    }

    public function technicalTestFileUrlFor(Applicant $applicant): string
    {
        return rtrim($this->baseUrlFor($applicant), '/')
            .'/'.$applicant->getKey()
            .'/technical-test-file';
    }

    public function technicalTestFileDownloadUrlFor(Applicant $applicant): string
    {
        return $this->technicalTestFileUrlFor($applicant).'?download=1';
    }

    private function removeUploadedDocument(Applicant $applicant): int
    {
        return $this->documentRemover->remove(
            $applicant,
            ApplicantDocument::TYPE_TECHNICAL_TEST,
            'technical_test_uploads',
        );
    }

    private function baseUrlFor(Applicant $applicant): string
    {
        $brandKey = $this->brandKeyFor($applicant);

        return (string) config(
            "technical_test_upload.brand_base_urls.{$brandKey}",
            config('technical_test_upload.brand_base_urls.rnb'),
        );
    }

    private function brandKeyFor(Applicant $applicant): string
    {
        $brandKey = Str::lower(trim((string) $applicant->brand_key));
        $baseUrls = (array) config('technical_test_upload.brand_base_urls', []);

        if ($brandKey !== '' && array_key_exists($brandKey, $baseUrls)) {
            return $brandKey;
        }

        return (string) config('technical_test_upload.default_brand', 'rnb');
    }
}
