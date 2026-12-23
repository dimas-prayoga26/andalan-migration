<?php

namespace App\Models;

use App\Models\Concerns\GeneratesCustomSequenceUuid;
use Database\Factories\SocialMediaAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A social media account owned by a company. Only public profile data is stored, never its login credentials.
 */
class SocialMediaAccount extends Model
{
    public const PLATFORM_INSTAGRAM = 'instagram';

    public const PLATFORM_FACEBOOK = 'facebook';

    public const PLATFORM_TIKTOK = 'tiktok';

    public const PLATFORM_YOUTUBE = 'youtube';

    public const PLATFORM_LINKEDIN = 'linkedin';

    public const PLATFORM_X = 'x';

    public const PLATFORM_THREADS = 'threads';

    public const PLATFORM_OTHER = 'other';

    use GeneratesCustomSequenceUuid;

    /** @use HasFactory<SocialMediaAccountFactory> */
    use HasFactory;

    protected $fillable = [
        'company_id',
        'platform',
        'account_name',
        'username',
        'url',
        'postiz_integration_id',
        'notes',
        'is_active',
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $attributes = [
        'is_active' => true,
    ];

    protected static function booted(): void
    {
        static::creating(function (self $socialMediaAccount): void {
            if (! is_string($socialMediaAccount->id) || trim($socialMediaAccount->id) === '') {
                $socialMediaAccount->id = static::generateCustomSequenceUuid('id');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id', 'id');
    }

    /**
     * The connected Meta channel. Accounts linked through Postiz have none.
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(SocialMediaChannel::class, 'postiz_integration_id', 'id');
    }

    public function isLinkedToPostiz(): bool
    {
        return is_string($this->postiz_integration_id) && $this->postiz_integration_id !== '';
    }

    /**
     * Platforms keyed by their stored value, with the label and Font Awesome icon shown in the CMS.
     *
     * @return array<string, array{label: string, icon: string}>
     */
    public static function platformOptions(): array
    {
        return [
            self::PLATFORM_INSTAGRAM => ['label' => 'Instagram', 'icon' => 'fa-brands fa-instagram'],
            self::PLATFORM_FACEBOOK => ['label' => 'Facebook', 'icon' => 'fa-brands fa-facebook'],
            self::PLATFORM_TIKTOK => ['label' => 'TikTok', 'icon' => 'fa-brands fa-tiktok'],
            self::PLATFORM_YOUTUBE => ['label' => 'YouTube', 'icon' => 'fa-brands fa-youtube'],
            self::PLATFORM_LINKEDIN => ['label' => 'LinkedIn', 'icon' => 'fa-brands fa-linkedin'],
            self::PLATFORM_X => ['label' => 'X (Twitter)', 'icon' => 'fa-brands fa-x-twitter'],
            self::PLATFORM_THREADS => ['label' => 'Threads', 'icon' => 'fa-brands fa-threads'],
            self::PLATFORM_OTHER => ['label' => 'Other', 'icon' => 'fa-solid fa-globe'],
        ];
    }
}
