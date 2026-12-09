<?php

namespace App\Console\Commands;

use App\Models\YoutubeChannel;
use App\Services\YouTube\YouTubeChannelService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * रोज़: हर workspace के YouTube channels — आँकड़े refresh (1 unit / channel),
 * Google access रद्द → "Reconnect" + एक email, 30 दिन से पुराने आँकड़े हटाओ (YouTube API Developer Policy)।
 */
class CheckYouTubeChannels extends Command
{
    protected $signature = 'youtube:check-channels';

    protected $description = 'Refresh YouTube channel statistics and flag channels that need reconnecting';

    public function handle(YouTubeChannelService $youtube, CurrentTenant $current): int
    {
        $channels = YoutubeChannel::withoutTenantScope()->with('tenant')->get();
        $counts = ['ok' => 0, 'error' => 0, 'skipped' => 0];

        foreach ($channels as $channel) {
            try {
                $counts[$current->runAs($channel->tenant, fn () => $youtube->checkHealth($channel))]++;
            } catch (Throwable $e) {
                $this->warn("Workspace #{$channel->tenant_id}: {$e->getMessage()}");
            }
        }

        $this->info("Checked {$channels->count()} YouTube channel(s): {$counts['ok']} refreshed, {$counts['error']} need reconnecting, {$counts['skipped']} skipped (quota / network).");

        return self::SUCCESS;
    }
}
