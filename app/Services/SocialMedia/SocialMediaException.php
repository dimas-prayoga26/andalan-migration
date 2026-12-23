<?php

namespace App\Services\SocialMedia;

use RuntimeException;

/**
 * A social media request that failed, with a message that is safe to show in the CMS.
 */
class SocialMediaException extends RuntimeException {}
