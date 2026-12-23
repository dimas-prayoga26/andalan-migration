<?php

namespace App\Console\Commands;

use App\Services\Meta\MetaMediaStore;
use App\Services\Meta\MetaPostPublisher;
use App\Services\Meta\MetaStatsRecorder;
use Illuminate\Console\Command;

class PublishDueSocialMediaPosts extends Command
{
    protected $signature = 'social-media:publish-due';

    protected $description = 'Send scheduled social media posts that are due to Facebook and Instagram, then record account totals when they are due';

    public function handle(MetaPostPublisher $publisher, MetaMediaStore $media, MetaStatsRecorder $stats): int
    {
        $publishedCount = $publisher->publishDue();
        $media->prune();
        $stats->recordDue();
        $this->info("Published {$publishedCount} social media post(s).");

        return self::SUCCESS;
    }
}
