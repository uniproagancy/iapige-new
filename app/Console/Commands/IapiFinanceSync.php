<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BankPaymentReview as Review;
use App\Models\User;
use App\Services\Accounting\BankPaymentReview;
use App\Services\Accounting\OperatorCommissionExportData;
use App\Services\AccountingSheets\BankFinanceReportPlanner;
use App\Services\AccountingSheets\CancelledOrdersSheetPlanner;
use App\Services\AccountingSheets\DeliverySnapshotSource;
use App\Services\AccountingSheets\GoogleSheetsClient;
use App\Services\AccountingSheets\MonthlyOrderBankReview;
use App\Services\AccountingSheets\MonthlyOrderSheetLayout;
use App\Services\AccountingSheets\SheetsSyncPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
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
    private const REVIEW_PROTECTION = 'IAPI • საბანკო შემოწმება';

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
            // Only a full scheduled run can import decisions. The opt-in file
            // lives beside the private service-account credentials.
            $refreshReports = ! $this->option('from') && ! $this->option('to') && Schema::hasTable(Review::TABLE);
            $owner = $refreshReports ? $this->configuredReviewOwner($credential) : null;

            $client = new GoogleSheetsClient(self::WORKBOOK, $credential, false, $owner !== null);
            $planner = new SheetsSyncPlanner();
            $cancellations = new CancelledOrdersSheetPlanner();
            $before = $client->readWorkbook();
            $before = (new MonthlyOrderSheetLayout($before))->logicalWorkbook($before);
            $known = $planner->knownDeliveryIds($before);
            $knownKeys = $planner->knownLineKeys($before);
            $knownCancelled = $cancellations->knownLineKeys($before);
            $sourceKeys = array_values(array_unique(array_merge($knownKeys, $knownCancelled)));
            $payments = app(BankPaymentReview::class);
            $readSource = function () use ($source, $from, $to, $known, $sourceKeys, $refreshReports, $payments): array {
                $deliveries = $source->snapshot($from, $to, $known, $sourceKeys);

                return $refreshReports
                    ? [$deliveries, $payments->rowsForSync($from, $to), $this->operatorMonths()]
                    : [$deliveries, [], []];
            };
            [$snapshot, $bankRows, $operatorMonths] = DB::transaction($readSource);
            unset($before);

            // Re-read immediately before planning so edits made while the source
            // snapshot was loading are included. Fail closed on changed identities.
            $fresh = $client->readWorkbook();
            $trustedSheetIds = [];
            $bankWritebackKey = null;
            $actor = null;
            if ($owner !== null) {
                $actor = $this->verifiedReviewActor($client, $owner);
                $applicationKey = config('app.key');
                if ($actor !== null && is_string($applicationKey) && strlen($applicationKey) >= 32) {
                    $bankWritebackKey = hash_hmac('sha256', 'iapi:bank-review:v2:'.self::WORKBOOK, $applicationKey);
                    [$fresh, $trustedSheetIds] = $this->protectedReviewSheets($client, $fresh, $owner, $apply);
                } else {
                    $this->warn('Bank decisions were not imported: the authorized workbook owner could not be verified.');
                }
            }
            // If protection or owner verification is temporarily unavailable,
            // leave selections in existing review columns intact.
            $layout = new MonthlyOrderSheetLayout($fresh, $trustedSheetIds, $bankWritebackKey, $owner !== null);
            $fresh = $layout->logicalWorkbook($fresh);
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

            if ($apply && $actor !== null && $trustedSheetIds !== []) {
                $decisions = $layout->sheetReviewDecisions($bankRows);
                $imported = 0;
                foreach ($decisions as $decision) {
                    try {
                        $payments->decideFromSheet(
                            $decision['delivery_id'], $actor, $decision['decision'],
                            $decision['order_number'], $decision['expected_version'],
                        );
                        $imported++;
                    } catch (ModelNotFoundException | ValidationException) {
                        $this->warn('A bank review changed while syncing. The site decision takes precedence.');
                    }
                }
                if ($decisions !== []) {
                    [$snapshot, $bankRows, $operatorMonths] = DB::transaction($readSource);
                }
                $this->line('Protected bank review sheets: '.count($trustedSheetIds).' | imported decisions: '.$imported);
            }

            if ($refreshReports) {
                $snapshot['monthly_operator_commission'] = $operatorMonths;
            }
            $plan = $planner->plan($fresh, $snapshot);
            $cancelPlan = $cancellations->plan($fresh, $snapshot);
            // Both views reconcile against the same snapshot in one atomic batch.
            $plan['requests'] = array_merge($plan['requests'], $cancelPlan['requests']);
            $plan['stats'] = array_merge($plan['stats'], $cancelPlan['stats']);
            $plan['warnings'] = array_merge($plan['warnings'], $cancelPlan['warnings']);
            $plan['requests'] = $layout->plannedRequests($plan['requests'], $planner->plannedSheets(), $refreshReports ? $bankRows : null);
            if ($refreshReports) {
                foreach ([BankFinanceReportPlanner::BANK_SHEET_ID => BankFinanceReportPlanner::BANK_TITLE,
                    BankFinanceReportPlanner::OPERATOR_SHEET_ID => BankFinanceReportPlanner::OPERATOR_TITLE] as $id => $title) {
                    $properties = $fresh['sheets'][$id]['properties'] ?? [];
                    if (($properties['title'] ?? null) === $title && ! ($properties['hidden'] ?? false)) {
                        $plan['requests'][] = ['updateSheetProperties' => [
                            'properties' => ['sheetId' => $id, 'hidden' => true], 'fields' => 'hidden',
                        ]];
                    }
                }
            }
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
            $after = (new MonthlyOrderSheetLayout($after))->logicalWorkbook($after);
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

    private function configuredReviewOwner(string $credentials): ?string
    {
        $path = dirname($credentials).'/bank-review-owner';
        if (! is_file($path)) {
            return null;
        }
        $email = strtolower(trim((string) file_get_contents($path)));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('Private workbook bank-review owner configuration is invalid.');
        }

        return $email;
    }

    private function verifiedReviewActor(GoogleSheetsClient $client, string $owner): ?User
    {
        $match = User::query()->where('email', $owner)->get();
        if ($match->count() !== 1 || ! $match->first()->isAdmin()) {
            return null;
        }
        try {
            return $client->confirmedWorkbookOwner($owner) ? $match->first() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function protectedReviewSheets(GoogleSheetsClient $client, array $workbook, string $owner, bool $apply): array
    {
        $service = strtolower($client->serviceAccountEmail());
        $trusted = [];
        $requests = [];
        foreach ($workbook['sheets'] as $id => $sheet) {
            if (($sheet['properties']['hidden'] ?? false) || ! SheetsSyncPlanner::isManagedTitle($sheet['properties']['title'])
                || ($sheet['rows'][6][6]['stringValue'] ?? null) !== MonthlyOrderBankReview::HEADER) {
                continue;
            }
            $range = ['sheetId' => $id, 'startColumnIndex' => 6, 'endColumnIndex' => 7];
            $protections = $sheet['protectedRanges'] ?? [];
            $ours = array_filter($protections, fn (array $item) => ($item['description'] ?? null) === self::REVIEW_PROTECTION);
            if ($ours === []) {
                $requests[] = ['addProtectedRange' => ['protectedRange' => [
                    'range' => $range, 'description' => self::REVIEW_PROTECTION,
                    'warningOnly' => false, 'editors' => ['users' => [$owner, $service]],
                ]]];
                continue;
            }
            foreach ($ours as $protection) {
                $editors = $protection['editors'] ?? [];
                $rangeMatches = ! array_diff_assoc($range, $protection['range'] ?? [])
                    && ! isset($protection['range']['endRowIndex']) && ($protection['range']['startRowIndex'] ?? 0) === 0;
                $users = array_map('strtolower', $editors['users'] ?? []);
                if ($rangeMatches && in_array($service, $users, true)
                    && ! array_diff($users, [$owner, $service]) && empty($editors['groups'])
                    && empty($editors['domainUsersCanEdit']) && empty($protection['unprotectedRanges'])
                    && empty($protection['warningOnly']) && ($protection['requestingUserCanEdit'] ?? false) === true) {
                    $trusted[] = $id;
                    break;
                }
            }
        }
        if ($apply && $requests !== []) {
            try {
                $client->apply($requests);
                return $this->protectedReviewSheets($client, $client->readWorkbook(), $owner, false);
            } catch (\RuntimeException) {
                $this->warn('Bank review sheets could not be protected. Unverified sheets cannot submit decisions.');
            }
        }

        return [$workbook, $trusted];
    }

    private function operatorMonths(): array
    {
        $payroll = app(OperatorCommissionExportData::class);
        $firstMonth = CarbonImmutable::parse(self::FIRST_DAY, 'Asia/Tbilisi')->startOfMonth();
        $currentMonth = CarbonImmutable::now('Asia/Tbilisi')->startOfMonth();
        $months = [];
        for ($month = $firstMonth; $month <= $currentMonth; $month = $month->addMonth()) {
            $months[$month->format('Y-m')] = $payroll->period($month->toDateString(), $month->endOfMonth()->toDateString());
        }

        return $months;
    }
}
