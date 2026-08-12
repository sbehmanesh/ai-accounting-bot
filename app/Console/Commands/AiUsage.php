<?php

namespace App\Console\Commands;

use App\Models\AiRequest;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Sum AI token usage and estimated cost over a time window, optionally per
 * user (Decision 11; spec: observability).
 *
 * Examples:
 *   php artisan ai:usage                     # last 24 hours
 *   php artisan ai:usage --since=2026-08-01  # since a specific date
 *   php artisan ai:usage --days=7            # last 7 days
 *   php artisan ai:usage --user=1            # specific user only
 */
class AiUsage extends Command
{
    protected $signature = 'ai:usage
        {--since= : Starting date (Y-m-d or relative like "7 days ago")}
        {--days= : Number of days back from now (overrides --since)}
        {--user= : Filter by user ID}';

    protected $description = 'Show AI token usage and estimated cost summary';

    public function handle(): int
    {
        $query = AiRequest::query();

        // Date window
        $since = $this->resolveSince();
        if ($since !== null) {
            $query->where('created_at', '>=', $since);
        }

        // Optional user filter
        $userId = $this->option('user');
        if ($userId !== null) {
            $query->where('user_id', (int) $userId);
        }

        $stats = (clone $query)
            ->selectRaw('
                COUNT(*) as total_requests,
                COALESCE(SUM(total_tokens), 0) as total_tokens,
                COALESCE(SUM(estimated_cost), 0) as total_cost,
                COALESCE(SUM(prompt_tokens), 0) as total_prompt_tokens,
                COALESCE(SUM(completion_tokens), 0) as total_completion_tokens,
                AVG(latency_ms) as avg_latency_ms
            ')
            ->first();

        $totalRequests = (int) ($stats->total_requests ?? 0);
        $totalTokens = (int) ($stats->total_tokens ?? 0);
        $totalCost = (float) ($stats->total_cost ?? 0);
        $totalPrompt = (int) ($stats->total_prompt_tokens ?? 0);
        $totalCompletion = (int) ($stats->total_completion_tokens ?? 0);
        $avgLatency = $stats->avg_latency_ms !== null ? round((float) $stats->avg_latency_ms, 1) : 'N/A';

        $window = $since ? $since->toDateString() : 'all time';
        $userLabel = $userId !== null ? " (user #{$userId})" : '';

        $this->table(
            ['Metric', 'Value'],
            [
                ['Period', $window.$userLabel],
                ['Total requests', (string) $totalRequests],
                ['Total tokens', number_format($totalTokens)],
                ['Prompt tokens', number_format($totalPrompt)],
                ['Completion tokens', number_format($totalCompletion)],
                ['Estimated cost (USD)', number_format($totalCost, 6)],
                ['Avg latency (ms)', (string) $avgLatency],
            ]
        );

        // Also log the summary for persistent observability.
        Log::channel('ai')->info('ai:usage summary', [
            'since' => $window,
            'user_id' => $userId !== null ? (int) $userId : null,
            'total_requests' => $totalRequests,
            'total_tokens' => $totalTokens,
            'total_cost' => $totalCost,
        ]);

        return self::SUCCESS;
    }

    /**
     * Resolve the start of the reporting window.
     */
    private function resolveSince(): ?Carbon
    {
        $days = $this->option('days');
        if ($days !== null) {
            return now()->subDays((int) $days)->startOfDay();
        }

        $since = $this->option('since');
        if ($since !== null) {
            $parsed = Carbon::parse($since);
            if ($parsed->isFuture()) {
                $this->warn('--since is in the future; using now instead.');
                $parsed = now();
            }

            return $parsed->startOfDay();
        }

        // Default: last 24 hours.
        return now()->subDay();
    }
}
