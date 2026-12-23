<?php

namespace App\Console\Commands;

use App\Services\Meta\MetaMediaStore;
use App\Services\Meta\MetaPostPublisher;
use Illuminate\Console\Command;

class PublishDueSocialMediaPosts extends Command
{
    protected $signature = 'social-media:publish-due';

    protected $description = 'Send scheduled social media posts that are due to Facebook and Instagram';

    public function handle(MetaPostPublisher $publisher, MetaMediaStore $media): int
    {
        $publishedCount = $publisher->publishDue();
        $media->prune();
        $this->info("Published {$publishedCount} social media post(s).");

        return self::SUCCESS;
    }
}
