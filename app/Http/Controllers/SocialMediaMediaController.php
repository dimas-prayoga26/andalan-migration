<?php

namespace App\Http\Controllers;

use App\Models\SocialMediaPost;
use App\Services\Meta\MetaException;
use App\Services\Meta\MetaMediaStore;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Lets Meta download the media of a post through a signed link that expires.
 */
class SocialMediaMediaController extends Controller
{
    public function show(MetaMediaStore $media, SocialMediaPost $socialMediaPost, int $index): BinaryFileResponse
    {
        try {
            $file = $media->describe((string) ($socialMediaPost->media[$index]['path'] ?? ''));
        } catch (MetaException) {
            abort(404);
        }

        return response()->file($media->absolutePath($file['path']), [
            'Content-Type' => $file['type'] === SocialMediaPost::MEDIA_VIDEO ? 'video/mp4' : 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
