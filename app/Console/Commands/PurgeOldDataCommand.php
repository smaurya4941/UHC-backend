<?php

namespace App\Console\Commands;

use App\Support\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Nightly retention. Removes only operational leftovers: delivered in-app notifications (their delivery rows go with
 * them), processed notification intents, lapsed idempotency keys and stale password-reset tokens.
 * Never touches the audit log, appointments, payments, prescriptions, consents or rental records.
 */
class PurgeOldDataCommand extends Command
{
    protected $signature = 'uhc:purge-old-data';

    protected $description = 'Delete expired operational data (notifications, intents, idempotency keys, reset tokens)';

    private const BATCH = 2000;

    public function handle(): int
    {
        $cutoff = now()->subDays((int) Settings::get('retention.notification_days'));

        $counts = [
            'notifications' => $this->purge('notifications', fn ($q) => $q->where('created_at', '<', $cutoff)),
            'notification_intents' => $this->purge('notification_intents', fn ($q) => $q->whereNotNull('processed_at')->where('created_at', '<', $cutoff)),
            'idempotency_keys' => $this->purge('idempotency_keys', fn ($q) => $q->where('expires_at', '<=', now())),
            'password_reset_tokens' => $this->purge('password_reset_tokens', fn ($q) => $q->where('created_at', '<', now()->subDay())),
        ];
        foreach ($counts as $table => $n) {
            $this->line(sprintf('%-24s %d deleted', $table, $n));
        }

        return self::SUCCESS;
    }

    /** Deletes in batches so a large backlog never holds a long lock. */
    private function purge(string $table, callable $where): int
    {
        $total = 0;
        do {
            $n = $where(DB::table($table))->limit(self::BATCH)->delete();
            $total += $n;
        } while ($n === self::BATCH);

        return $total;
    }
}
