<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\AccountingSheets\DeliverySnapshotSource;
use App\Services\AccountingSheets\CancelledOrdersSheetPlanner;
use App\Services\AccountingSheets\GoogleSheetsClient;
use App\Services\AccountingSheets\SheetsSyncPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class IapiFinanceSync extends Command
{
    protected $signature = 'iapi:finance-sync
        {--apply : Write the planned changes into the private workbook}
        {--from= : Earliest scheduled delivery date (default 2026-11-30)}
        {--to= : Last scheduled delivery date (default 90 days ahead)}
        {--credentials= : Absolute path to the private service account JSON file}';

    protected $description = 'Reconcile deliveries into the private financial Google workbook (read-only unless --apply).';

    private const WORKBOOK = '1WFy1bkWy-0FKnYxNFjvmdrs1OBibQwTiYf4GezJUFdQ';
    private const FIRST_DAY = '2026-11-30';

    public function handle(DeliverySnapshotSource $source): int
    {
        $lock = null;
        $locked = false;
        try {
            $lock = Cache::lock('iapi:finance-sheets:sync:v1', 600);
            $locked = $lock->get();
            if (! $locked) {
                $this->warn('Another finance synchronization is running. No changes made.');
                return self::SUCCESS;
            }

            $credential = (string) ($this->option('credentials') ?: '/home/unipro/iapi-finance-sync/credentials.json');
            $from = (string) ($this->option('from') ?: self::FIRST_DAY);
            $to = (string) ($this->option('to') ?: CarbonImmutable::now('Asia/Tbilisi')->addDays(90)->toDateString());
            $apply = (bool) $this->option('apply');

            $client = new GoogleSheetsClient(self::WORKBOOK, $credential);
            $planner = new SheetsSyncPlanner();
            $cancellations = new CancelledOrdersSheetPlanner();
            $before = $client->readWorkbook();
            $known = $planner->knownDeliveryIds($before);
            $knownKeys = $planner->knownLineKeys($before);
            $knownCancelled = $cancellations->knownLineKeys($before);
            $sourceKeys = array_values(array_unique(array_merge($knownKeys, $knownCancelled)));
            $snapshot = $source->snapshot($from, $to, $known, $sourceKeys);
            unset($before);

            // Re-read immediately before planning so edits made while the source
            // snapshot was loading are included. Fail closed on changed identities.
            $fresh = $client->readWorkbook();
            $freshKnown = $planner->knownDeliveryIds($fresh);
            $freshKeys = $planner->knownLineKeys($fresh);
            $freshCancelled = $cancellations->knownLineKeys($fresh);
            sort($known, SORT_STRING);
            sort($freshKnown, SORT_STRING);
            sort($knownKeys, SORT_STRING);
            sort($freshKeys, SORT_STRING);
            sort($knownCancelled, SORT_STRING);
            sort($freshCancelled, SORT_STRING);
            if ($known !== $freshKnown || $knownKeys !== $freshKeys || $knownCancelled !== $freshCancelled) {
                $this->warn('Workbook order identities changed during preparation. No changes made; retry.');
                return self::FAILURE;
            }

            $plan = $planner->plan($fresh, $snapshot);
            $cancelPlan = $cancellations->plan($fresh, $snapshot);
            // Both views reconcile against the same snapshot in one atomic batch.
            $plan['requests'] = array_merge($plan['requests'], $cancelPlan['requests']);
            $plan['stats'] = array_merge($plan['stats'], $cancelPlan['stats']);
            $plan['warnings'] = array_merge($plan['warnings'], $cancelPlan['warnings']);
            $this->line(($apply ? 'APPLY' : 'DRY RUN').' | '.$from.' through '.$to);
            $this->line('Source deliveries: '.count($snapshot['delivery_ids']).' | positions: '.count($snapshot['lines']));
            foreach ($plan['stats'] as $name => $count) {
                $this->line($name.': '.(int) $count);
            }
            foreach ($plan['warnings'] as $warning) {
                $this->warn($warning);
            }
            $this->line('Atomic changes planned: '.count($plan['requests']));
            if (! $apply) {
                $this->info('Dry run finished. No financial sheet cells were modified.');
                return self::SUCCESS;
            }

            $client->apply($plan['requests']);
            // Transport confirms the whole atomic API batch. Read from Sheets
            // again rather than claiming completion from the submitted request.
            $after = $client->readWorkbook();
            $afterIds = $planner->knownDeliveryIds($after);
            $afterKeys = array_fill_keys($planner->knownLineKeys($after), true);
            $deletedKeys = array_fill_keys($snapshot['confirmed_deleted_keys'], true);
            // Precisely check stable positions, not only order IDs: the latter
            // may legitimately disappear when every position was deleted.
            foreach ($freshKeys as $key) {
                $deleted = isset($deletedKeys[$key]);
                $present = isset($afterKeys[$key]);
                if ($deleted === $present) {
                    $this->error($deleted
                        ? 'A confirmed deleted delivery position is still present after reconciliation.'
                        : 'A previously known delivery position is missing after reconciliation. Investigate before scheduling.');
                    return self::FAILURE;
                }
            }
            foreach ($snapshot['lines'] as $line) {
                if (! isset($afterKeys[$line['key']])) {
                    $this->error('A source delivery position is missing after reconciliation. Investigate before scheduling.');
                    return self::FAILURE;
                }
            }
            $afterCancelled = $cancellations->knownLineKeys($after);
            sort($afterCancelled, SORT_STRING);
            if ($afterCancelled !== $cancelPlan['expected_active_keys']) {
                $this->error('Cancellation list identities did not reconcile as expected. Investigate before scheduling.');
                return self::FAILURE;
            }
            $this->info('Financial synchronization completed. Managed deliveries: '.count($afterIds));
            return self::SUCCESS;
        } catch (Throwable $e) {
            // Do not print HTTP payloads, credential contents, or customer records.
            // The planner and transport produce operational messages without PII.
            $isSafe = $e instanceof \RuntimeException
                && ! $e instanceof \Illuminate\Http\Client\ConnectionException
                && ! $e instanceof \Illuminate\Database\QueryException;
            $this->error($isSafe ? $e->getMessage() : 'Financial synchronization stopped. Review server/API connectivity and configuration.');
            return self::FAILURE;
        } finally {
            if ($locked && $lock !== null) {
                $lock->release();
            }
        }
    }
}
