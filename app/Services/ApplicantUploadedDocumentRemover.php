<?php

namespace App\Services;

use App\Models\Applicant;
use App\Models\ApplicantDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Removes files that applicants uploaded through the separate upload projects. The files live in
 * those projects, so each disk root must be configured before a file can be deleted.
 */
class ApplicantUploadedDocumentRemover
{
    public function remove(Applicant $applicant, string $documentType, string $diskName): int
    {
        return DB::transaction(function () use ($applicant, $documentType, $diskName): int {
            $documents = $applicant->documents()
                ->where('document_type', $documentType)
                ->get(['id', 'file_path']);

            if ($documents->isEmpty()) {
                return 0;
            }

            ApplicantDocument::query()->whereKey($documents->modelKeys())->delete();

            DB::afterCommit(function () use ($applicant, $diskName, $documents): void {
                $this->deleteFiles($applicant, $diskName, $documents->pluck('file_path')->filter()->values()->all());
            });

            return $documents->count();
        });
    }

    /**
     * @param  array<int, string>  $filePaths
     */
    private function deleteFiles(Applicant $applicant, string $diskName, array $filePaths): void
    {
        if (blank(config("filesystems.disks.{$diskName}.root"))) {
            Log::warning('Applicant upload files were not deleted because the disk root is not configured.', [
                'applicant_id' => $applicant->getKey(),
                'disk' => $diskName,
                'file_paths' => $filePaths,
            ]);

            return;
        }

        foreach ($filePaths as $filePath) {
            if (! Storage::disk($diskName)->delete($filePath)) {
                Log::warning('Applicant upload file could not be deleted.', [
                    'applicant_id' => $applicant->getKey(),
                    'disk' => $diskName,
                    'file_path' => $filePath,
                ]);
            }
        }
    }
}
