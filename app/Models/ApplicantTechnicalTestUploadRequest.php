<?php

namespace App\Models;

use App\Models\Concerns\GeneratesCustomSequenceUuid;
use App\Models\Concerns\HasUploadLinkToken;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicantTechnicalTestUploadRequest extends Model
{
    use GeneratesCustomSequenceUuid;
    use HasUploadLinkToken;

    protected $fillable = [
        'applicant_id',
        'token_hash',
        'expires_at',
        'used_at',
        'revoked_at',
        'created_by',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $uploadRequest): void {
            if (! is_string($uploadRequest->id) || trim($uploadRequest->id) === '') {
                $uploadRequest->id = static::generateCustomSequenceUuid('id');
            }

            if (blank($uploadRequest->token_hash)) {
                $uploadRequest->token_hash = $uploadRequest->linkTokenHash();
            }
        });
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class, 'applicant_id', 'id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isUsable(): bool
    {
        return $this->used_at === null
            && $this->revoked_at === null
            && ! $this->isExpired();
    }
}
