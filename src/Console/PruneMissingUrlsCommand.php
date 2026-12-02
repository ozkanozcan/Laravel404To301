<?php

namespace OzkanOzcan\Laravel404To301\Console;

use Illuminate\Console\Command;
use OzkanOzcan\Laravel404To301\Models\MissingUrl;

class PruneMissingUrlsCommand extends Command
{
    protected $signature = 'redirect:prune-missing
                            {--days=30 : Delete records not seen in this many days}
                            {--max= : Keep at most this many rows (default: config redirect404.max_missing_urls, 0 = no limit)}
                            {--dry-run : Show how many records would be deleted without actually deleting}';

    protected $description = 'Delete old missing URL records that have not been seen recently';

    public function handle(): int
    {
        $days   = (int) $this->option('days');
        $dryRun = (bool) $this->option('dry-run');
        $max    = $this->option('max') !== null
            ? (int) $this->option('max')
            : (int) config('redirect404.max_missing_urls', 10000);

        $cutoff = now()->subDays($days);

        $query = MissingUrl::where(function ($q) use ($cutoff) {
            $q->where('last_seen_at', '<', $cutoff)->orWhereNull('last_seen_at');
        });

        $count = $query->count();

        if ($dryRun) {
            $this->components->warn("[Dry run] Would delete {$count} missing URL record(s) older than {$days} days.");

            if ($max > 0) {
                $excess = max(0, MissingUrl::count() - $count - $max);
                $this->components->warn("[Dry run] Would delete {$excess} more record(s) to stay within the limit of {$max}.");
            }

            return self::SUCCESS;
        }

        if ($count > 0) {
            $query->delete();
        }

        $this->components->info("Deleted {$count} missing URL record(s) older than {$days} days.");

        if ($max > 0) {
            $trimmed = MissingUrl::pruneToLimit($max);
            $this->components->info("Deleted {$trimmed} record(s) over the limit of {$max}.");
        }

        return self::SUCCESS;
    }
}
