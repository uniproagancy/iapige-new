<?php

namespace App\Services\AccountingSheets;

use App\Services\Accounting\CurrencyTextMoney;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Pure, deterministic reconciliation planner. No database or HTTP access. */
final class SheetsSyncPlanner
{
    private const MONTHS = [1 => 'იანვარი', 'თებერვალი', 'მარტი', 'აპრილი', 'მაისი', 'ივნისი', 'ივლისი', 'აგვისტო', 'სექტემბერი', 'ოქტომბერი', 'ნოემბერი', 'დეკემბერი'];
    private const ACTIVE = ['ჩასაბარებელი', 'აღებულია', 'ჩაბარებულია'];
    private const STATUS = ['pending' => 'ჩასაბარებელი', 'picked_up' => 'აღებულია', 'delivered' => 'ჩაბარებულია', 'held' => 'შეჩერებულია', 'cancelled' => 'გაუქმებულია', 'inactive' => 'ამოღებულია'];
    private const DAY_HEADER = 'დღის შეკვეთები';
    private const DAY_TOTAL = 'დღის ჯამი';
    private const MONTH_TOTAL = 'თვის ჯამი';
    private const MONTH_PAYROLL = 'ოპერატორების საკომისიო';
    private const PAYROLL_TOTAL = 'საკომისიოს ჯამი';
    private const AGENT_COMMISSION = 'აგენტის 2%';
    private const AGENT_RATE = '2%';
    private const DECEMBER_SUMMARY = 321055282;
    private const LEGACY = '30.11.2026';
    private const LEGACY_ID = 30112026;
    private const DISPLAY_COLS = 29;
    private const COLS = 30;
    private const CASH_COLUMN = 29;
    private const CASH_HEADER = 'IAPI:delivered_cash_gross:v1';
    private const OPERATOR_COLUMN = 12;
    private const OPERATOR_HEADER = 'ოპერატორი';
    private const SUPPLIER_SKU_HEADER = 'მომწოდებლის SKU';
    private array $sheets = [];
    private array $requests = [];
    private array $warnings = [];
    private array $stats = [];
    private array $touched = [];
    private array $removedDays = [];
    private array $changedReferences = [];
    private array $textLayoutKeys = [];
    private ?array $generatedShapes = null;

    public static function isManagedTitle(string $title): bool
    {
        if ($title === self::LEGACY) {
            return true;
        }
        foreach (self::MONTHS as $month) {
            if (preg_match('/^'.preg_quote($month, '/').' [0-9]{4}$/uD', $title)) {
                return true;
            }
        }
        return false;
    }

    public function knownDeliveryIds(array $workbook): array
    {
        $this->sheets = $workbook['sheets'] ?? [];
        $ids = [];
        foreach (array_keys($this->index()) as $key) {
            $ids[$this->deliveryId($key)] = true;
        }
        return array_map('strval', array_keys($ids));
    }

    /** @return list<string> */
    public function knownLineKeys(array $workbook): array
    {
        $this->sheets = $workbook['sheets'] ?? [];
        return array_keys($this->index());
    }

    public function plannedSheets(): array
    {
        return $this->sheets;
    }

    public function plan(array $workbook, array $snapshot): array
    {
        $this->sheets = $workbook['sheets'] ?? [];
        $this->requests = $this->warnings = $this->touched = $this->removedDays = $this->changedReferences = [];
        $this->textLayoutKeys = [];
        $this->stats = ['created_months' => 0, 'inserted' => 0, 'updated' => 0, 'moved' => 0, 'deleted' => 0, 'removed_days' => 0, 'spacers_added' => 0, 'spacers_removed' => 0, 'unchanged' => 0, 'manual_transfer_cells' => 0, 'preserved_missing' => 0, 'normalized_currency_cells' => 0];
        $this->validateWorkbook();
        if (! isset($snapshot['lines'], $snapshot['delivery_ids'], $snapshot['missing_known_delivery_ids']) || ! is_array($snapshot['lines']) || ! is_array($snapshot['delivery_ids']) || ! is_array($snapshot['missing_known_delivery_ids'])) {
            throw new RuntimeException('Incomplete accounting delivery snapshot; no changes planned.');
        }
        $monthlyPayroll = $snapshot['monthly_operator_commission'] ?? null;
        if ($monthlyPayroll !== null && ! is_array($monthlyPayroll)) {
            throw new RuntimeException('Invalid monthly commission snapshot.');
        }
        foreach ($this->sheets as $id => $sheet) {
            if (self::isManagedTitle($sheet['properties']['title'] ?? '')) {
                $this->ensureDisplayMirrors((int) $id);
                $this->ensureCashSourceColumn((int) $id);
                $this->ensureOperatorColumn((int) $id);
                $this->ensureLineTotalHeaders((int) $id);
            }
        }
        $original = $this->index();
        $this->normalizeManualCurrencyText($original);
        $confirmed = [];
        $confirmedKeys = $snapshot['confirmed_deleted_keys'] ?? [];
        if (! is_array($confirmedKeys)) {
            throw new RuntimeException('Invalid authoritative deletion snapshot.');
        }
        foreach ($confirmedKeys as $key) {
            if (! is_string($key) || ! preg_match('/^delivery:[1-9][0-9]*:line:[1-9][0-9]*$/D', $key)) {
                throw new RuntimeException('Invalid authoritative deleted position ID.');
            }
            $confirmed[$key] = true;
        }
        $oldFirst = [];
        $manualOwner = [];
        foreach ($original as $key => $ref) {
            $delivery = $this->deliveryId($key);
            foreach ([8, 24] as $col) {
                if ($this->cell($ref['sheet'], $ref['row'], $col) !== null) {
                    if (isset($manualOwner[$delivery][$col]) && $manualOwner[$delivery][$col] !== $key) {
                        throw new RuntimeException('Multiple manual once-only expenses exist for one delivery; resolve before synchronization.');
                    }
                    $manualOwner[$delivery][$col] = $key;
                }
            }
            if ($this->cell($ref['sheet'], $ref['row'], 19) === ['numberValue' => 1] || $this->value($ref['sheet'], $ref['row'], 19) === 1.0) {
                if (isset($oldFirst[$delivery])) {
                    throw new RuntimeException('Duplicate first order line in the workbook; resolve before synchronization.');
                }
                $oldFirst[$delivery] = $key;
            }
        }
        $lines = [];
        $newFirst = [];
        foreach ($snapshot['lines'] as $line) {
            $this->validateLine($line);
            $key = $line['key'];
            if (isset($lines[$key])) {
                throw new RuntimeException('Duplicate delivery position in source snapshot; no changes planned.');
            }
            if (isset($confirmed[$key])) {
                throw new RuntimeException('A source position is simultaneously present and confirmed deleted; no changes planned.');
            }
            $lines[$key] = $line;
            if ($line['first_line']) {
                $delivery = (string) $line['delivery_id'];
                if (isset($newFirst[$delivery])) {
                    throw new RuntimeException('Duplicate first delivery position in source snapshot.');
                }
                $newFirst[$delivery] = $key;
            }
        }
        // Preserve all older or missing records. Absence from a limited snapshot is not cancellation.
        foreach ($original as $key => $ref) {
            if (! isset($lines[$key]) && ! isset($confirmed[$key])) {
                $this->stats['preserved_missing']++;
            }
        }
        if ($this->stats['preserved_missing'] > 0) {
            $this->warnings[] = 'Existing workbook positions absent from the source snapshot are retained without changing status.';
        }
        if ($snapshot['missing_known_delivery_ids'] !== [] && $this->stats['preserved_missing'] > 0) {
            $this->warnings[] = 'Some previously known deliveries could not be re-read; unconfirmed missing records remain unchanged.';
        }
        // Deterministic order within each day. Existing rows are intentionally not sorted or rebuilt.
        uasort($lines, static fn (array $a, array $b): int => [$a['date'], (string) $a['delivery_id'], (string) $a['item_id']] <=> [$b['date'], (string) $b['delivery_id'], (string) $b['item_id']]);
        foreach ($lines as $key => $line) {
            $target = $this->targetSheet($line['date']);
            // A day appears only when there is a real source position for that date.
            // Existing complete groups are never rebuilt or removed.
            $newDay = false;
            if ($this->isLegacy($target)) {
                $this->group($target, $line['date']);
            } elseif (! isset($this->monthGroups($target)[$line['date']])) {
                $this->createDay($target, $line['date']);
                $newDay = true;
            }
            // Creating a missing earlier date may shift that position within the month.
            $ref = $this->index()[$key] ?? null;
            if ($ref !== null && $ref['sheet'] === $target && $this->orderDate($ref) === $line['date']) {
                if ($this->writeSource($ref['sheet'], $ref['row'], $line)) {
                    $this->stats['updated']++;
                } else {
                    $this->stats['unchanged']++;
                }
                continue;
            }

            $oldDate = $ref === null ? null : $this->orderDate($ref);
            $oldSheet = $ref['sheet'] ?? null;
            // Always insert a fresh row. A user may be typing manual expenses into an existing blank row.
            $destination = $newDay ? $this->group($target, $line['date'])['start'] : $this->insertOrderRow($target, $line['date']);
            if ($ref !== null) {
                $ref = $this->index()[$key]; // A same-sheet insertion may have shifted the source.
                $this->cutRow($ref, ['sheet' => $target, 'row' => $destination]);
                $this->restoreVacantOrderRow($ref['sheet'], $ref['row'], $oldDate);
                $this->touch($oldSheet, $oldDate);
                $this->stats['moved']++;
            } else {
                $this->stats['inserted']++;
            }
            $this->writeSource($target, $destination, $line, true);
            $this->writeOrderFormulas($target, $destination);
            $this->touch($target, $line['date']);
        }

        // A delivery's once-only courier/bank costs follow its first line if the product list changes.
        foreach ($newFirst as $delivery => $newKey) {
            $oldKey = $oldFirst[$delivery] ?? null;
            if ($oldKey !== null && $oldKey !== $newKey && ! isset($lines[$oldKey]) && ! isset($confirmed[$oldKey])) {
                throw new RuntimeException('An existing first delivery line disappeared from source. Manual review required before sync.');
            }
            foreach ([8, 24] as $col) {
                // Retain the expense owner even if every position was previously inactive (T=0).
                $owner = $manualOwner[$delivery][$col] ?? null;
                if ($owner === null || $owner === $newKey) {
                    continue;
                }
                $index = $this->index();
                $from = $index[$owner] ?? null;
                $to = $index[$newKey] ?? null;
                if ($from === null || $to === null || (! isset($lines[$owner]) && ! isset($confirmed[$owner]))) {
                    throw new RuntimeException('Cannot safely relocate existing order-level manual expenses.');
                }
                if ($this->cell($from['sheet'], $from['row'], $col) === null) {
                    continue;
                }
                if ($this->cell($to['sheet'], $to['row'], $col) !== null) {
                    throw new RuntimeException('Conflicting manual delivery expenses on two order positions; resolve before sync.');
                }
                // Atomic cut preserves the value entered at execution time, not this read snapshot.
                $this->requests[] = ['cutPaste' => ['source' => $this->grid($from['sheet'], $from['row'], $from['row'], $col, $col + 1),
                    'destination' => ['sheetId' => $to['sheet'], 'rowIndex' => $to['row'] - 1, 'columnIndex' => $col], 'pasteType' => 'PASTE_NORMAL']];
                $this->changedReferences[$from['sheet']] = $this->changedReferences[$to['sheet']] = true;
                $this->sheets[$to['sheet']]['rows'][$to['row']][$col] = $this->cell($from['sheet'], $from['row'], $col);
                unset($this->sheets[$from['sheet']]['rows'][$from['row']][$col]);
                if (isset($this->sheets[$from['sheet']]['notes'][$from['row']][$col])) {
                    $this->sheets[$to['sheet']]['notes'][$to['row']][$col] = $this->sheets[$from['sheet']]['notes'][$from['row']][$col];
                    unset($this->sheets[$from['sheet']]['notes'][$from['row']][$col]);
                }
                $this->stats['manual_transfer_cells']++;
            }
        }

        $this->deleteConfirmedOrders($confirmed);
        $this->cleanupUnusedDays();
        $this->clearInheritedGroupJunk();
        $this->normalizeDaySpacers();
        $this->sortActualOrdersBySupplier();
        $this->styleManagedOrderText();

        // Repair computed order cells even when no source fields changed. In particular,
        // a deleted formula or a typed literal is not a permanent financial input.
        $this->healOrderFormulas();
        foreach ($this->sheets as $id => $sheet) {
            $id = (int) $id;
            if (! self::isManagedTitle($sheet['properties']['title'] ?? '')) {
                continue;
            }
            $dates = $this->touched[$id] ?? [];
            if ($this->isLegacy($id)) {
                if ($dates !== []) {
                    $this->refreshLegacy($id);
                }
                $lastRow = $this->legacyFooterRow($id);
                if ($lastRow > 6 && class_exists(MonthlyOrderFilter::class)) {
                    array_push($this->requests, ...(new MonthlyOrderFilter())->plan($this->sheets[$id], $lastRow));
                }
                $this->refreshMonthlyFooter($id, '2026-11', $monthlyPayroll);
                continue; // Existing legacy footer + date-specific formulas are preserved structurally.
            }
            $groups = $this->monthGroups($id);
            foreach (array_keys($groups) as $date) {
                $this->refreshDay($id, $date);
            }
            if ($groups !== [] && class_exists(MonthlyOrderFilter::class)) {
                array_push($this->requests, ...(new MonthlyOrderFilter())->plan($this->sheets[$id], end($groups)['value']));
            }
            $this->refreshMonth($id);
            $this->refreshMonthlyFooter($id, $this->monthKey($id), $monthlyPayroll);
            if ($dates !== [] || isset($this->changedReferences[$id]) || isset($this->sheets[self::DECEMBER_SUMMARY])) {
                $this->refreshSeparateDecemberSummary($id);
            }
        }
        $this->index(); // Assert uniqueness after all planned structural operations.
        return ['requests' => $this->requests, 'stats' => $this->stats, 'warnings' => $this->warnings];
    }

    private function validateWorkbook(): void
    {
        if ($this->sheets === []) {
            throw new RuntimeException('No workbook state supplied.');
        }
        $titles = [];
        foreach ($this->sheets as $id => $sheet) {
            if (! is_array($sheet['properties'] ?? null) || ! isset($sheet['properties']['sheetId'], $sheet['properties']['title']) || (int) $sheet['properties']['sheetId'] !== (int) $id) {
                throw new RuntimeException('Unexpected workbook metadata.');
            }
            $title = $sheet['properties']['title'];
            if (isset($titles[$title])) {
                throw new RuntimeException('Duplicate worksheet name.');
            }
            $titles[$title] = true;
            if (! self::isManagedTitle($title)) {
                continue;
            }
            if ($this->value((int) $id, 6, 18) !== 'პოზიციის ID'
                || ! in_array($this->value((int) $id, 6, 6), ['შესყიდვის ფასი', 'შესყიდვის ჯამი'], true)
                || $this->value((int) $id, 6, 8) !== 'კურიერის ხარჯი') {
                throw new RuntimeException('Managed worksheet headers changed; review column layout before synchronization.');
            }
        }
    }

    private function ensureLineTotalHeaders(int $id): void
    {
        if (! in_array($this->value($id, 6, 7), [null, '', 'გაყიდვის ფასი', 'გაყიდვის ჯამი'], true)) {
            throw new RuntimeException('The sale column has an unexpected heading; review before changing its accounting mode.');
        }
        $this->writeValues($id, 6, [6 => $this->text('შესყიდვის ჯამი'), 7 => $this->text('გაყიდვის ჯამი')]);
        $instructions = $this->value($id, 5, 0);
        $oldInstructions = 'G — შესყიდვის ფასი ერთეულზე · I — კურიერი (ცარიელი = 0) · დღიური ხარჯები — ყვითელი F / J / K.';
        $expandedInstructions = strtr($oldInstructions, ['G —' => 'H —', 'I —' => 'J —', 'J —' => 'K —', 'K —' => 'L —', 'F / J / K' => 'F / K / L']);
        if (in_array($instructions, [$oldInstructions, $expandedInstructions], true)) {
            $this->writeValues($id, 5, [0 => $this->text($this->lineTotalInstructions())]);
        }
    }

    private function lineTotalInstructions(): string
    {
        return 'შესყიდვა და გაყიდვა — პოზიციის სრული თანხა (ყველა ცალი) · კურიერი — ერთხელ თითო შეკვეთაზე · ყვითელი უჯრები ხელით ივსება.';
    }

    /** Add the visible tail only when its existing columns are blank or known mirrors. */
    private function ensureDisplayMirrors(int $id): void
    {
        $cols = (int) $this->sheets[$id]['properties']['gridProperties']['columnCount'];
        if ($cols < 25) {
            throw new RuntimeException('Managed worksheet is missing internal columns; review before synchronization.');
        }
        if ($cols < self::COLS) {
            $this->requests[] = ['appendDimension' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'length' => self::COLS - $cols]];
            $this->sheets[$id]['properties']['gridProperties']['columnCount'] = self::COLS;
        }
        $oldTail = $this->value($id, 6, 25) === 'სრული ხარჯი'
            && $this->value($id, 6, 26) === 'მომწოდებელი'
            && $this->value($id, 6, 27) === 'შეკვეთის ნომერი'
            && in_array($this->value($id, 6, 28), [null, ''], true);
        $headers = [25 => 'სრული ხარჯი', 26 => 'მოგება (დღის ხარჯებამდე)', 27 => 'მომწოდებელი', 28 => 'შეკვეთის ნომერი'];
        $changed = [];
        foreach ($headers as $col => $label) {
            $header = $this->value($id, 6, $col);
            if ($header === $label || ($col === 26 && $header === 'მოგება')) {
                continue;
            }
            $oldSupplier = $col === 25 && $header === 'მომწოდებელი';
            $oldMirrorColumn = $oldTail && in_array($col, [26, 27], true) ? ($col === 26 ? 'L' : 'R') : null;
            if ($header !== null && $header !== '' && ! $oldSupplier && $oldMirrorColumn === null) {
                throw new RuntimeException('An existing display column has an unexpected heading; review before synchronization.');
            }
            foreach ($this->sheets[$id]['rows'] as $r => $cells) {
                if ($r === 6 || ! isset($cells[$col]) || ($cells[$col]['stringValue'] ?? null) === '') {
                    continue;
                }
                // A short-lived earlier layout may have used Z as its supplier mirror.
                // Only a recognized formula on a real order row is safe to replace.
                $oldSource = $oldSupplier ? 'L' : $oldMirrorColumn;
                if ($oldSource !== null && isset($cells[18]['stringValue'], $cells[$col]['formulaValue'])
                    && $this->formulaShape($cells[$col]['formulaValue']) === $this->formulaShape('=IF(S'.$r.'<>"",'.$oldSource.$r.',"")')) {
                    continue;
                }
                throw new RuntimeException('A proposed display column already contains unrelated values; review before synchronization.');
            }
            $changed[$col] = $this->text($label);
        }
        if ($changed === []) {
            return; // Already initialized; no formatting or visibility churn.
        }
        $this->writeValues($id, 6, $changed);
        $last = (int) $this->sheets[$id]['properties']['gridProperties']['rowCount'];
        $this->formatRange($id, 6, 6, 25, self::DISPLAY_COLS, $this->bandStyle() + ['wrapStrategy' => 'WRAP']);
        $this->formatRange($id, 7, $last, 25, self::DISPLAY_COLS, ['verticalAlignment' => 'MIDDLE', 'wrapStrategy' => 'WRAP', 'textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 10, 'foregroundColor' => $this->color(26, 39, 52)]]);
        $this->formatRange($id, 7, $last, 25, 27, ['numberFormat' => $this->moneyFormat()]);
        foreach ([25 => 135, 26 => 135, 27 => 125, 28 => 145] as $col => $width) {
            $this->requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => $col, 'endIndex' => $col + 1], 'properties' => ['pixelSize' => $width], 'fields' => 'pixelSize']];
        }
        foreach ($this->hiddenDeliveryColumns($id) as [$start, $end]) {
            $this->requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => $start, 'endIndex' => $end], 'properties' => ['hiddenByUser' => true], 'fields' => 'hiddenByUser']];
        }
        $this->requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => 25, 'endIndex' => self::DISPLAY_COLS], 'properties' => ['hiddenByUser' => false], 'fields' => 'hiddenByUser']];
        $this->appendStatusRules($id, $last, 25, self::DISPLAY_COLS);
    }

    /** Append source metadata only; never reuse a human's trailing column. */
    private function ensureCashSourceColumn(int $id): void
    {
        $header = $this->cell($id, 6, self::CASH_COLUMN);
        if ($header === $this->text(self::CASH_HEADER)) {
            return;
        }
        foreach ($this->sheets[$id]['rows'] as $cells) {
            if ($this->hasEnteredValue($cells[self::CASH_COLUMN] ?? null)) {
                throw new RuntimeException('The proposed cash-source column contains existing entries; no changes planned.');
            }
        }
        foreach ($this->sheets[$id]['notes'] ?? [] as $notes) {
            if (trim((string) ($notes[self::CASH_COLUMN] ?? '')) !== '') {
                throw new RuntimeException('The proposed cash-source column contains notes; no changes planned.');
            }
        }
        $this->writeValues($id, 6, [self::CASH_COLUMN => $this->text(self::CASH_HEADER)]);
        $this->requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => self::CASH_COLUMN, 'endIndex' => self::CASH_COLUMN + 1], 'properties' => ['hiddenByUser' => true], 'fields' => 'hiddenByUser']];
    }

    private function hiddenDeliveryColumns(int $id): array
    {
        return ! $this->isLegacy($id) && $this->value($id, 6, self::OPERATOR_COLUMN) === self::OPERATOR_HEADER
            ? [[11, 12], [13, 14], [15, 25], [self::CASH_COLUMN, self::CASH_COLUMN + 1]]
            : [[11, 14], [15, 25], [self::CASH_COLUMN, self::CASH_COLUMN + 1]];
    }

    private function ensureOperatorColumn(int $id): void
    {
        if ($this->isLegacy($id) || $this->value($id, 6, self::OPERATOR_COLUMN) !== self::SUPPLIER_SKU_HEADER) {
            return;
        }
        // The old hidden column belongs to the sync. Clear stale SKUs first,
        // including positions that this source snapshot cannot refresh.
        foreach ($this->sheets[$id]['rows'] as $row => $cells) {
            if ($row === 6 || ! $this->hasEnteredValue($cells[self::OPERATOR_COLUMN] ?? null)) {
                continue;
            }
            if ($row < 7 || ! isset($cells[18]['stringValue'], $cells[self::OPERATOR_COLUMN]['stringValue'])) {
                throw new RuntimeException('The old supplier SKU column contains unexpected values; review before migration.');
            }
            $this->writeValues($id, $row, [self::OPERATOR_COLUMN => null]);
        }
        $this->writeValues($id, 6, [self::OPERATOR_COLUMN => $this->text(self::OPERATOR_HEADER)]);
        $this->requests[] = ['updateDimensionProperties' => [
            'range' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => self::OPERATOR_COLUMN, 'endIndex' => self::OPERATOR_COLUMN + 1],
            'properties' => ['hiddenByUser' => false, 'pixelSize' => 145],
            'fields' => 'hiddenByUser,pixelSize',
        ]];
        $this->formatRange($id, 6, 6, self::OPERATOR_COLUMN, self::OPERATOR_COLUMN + 1, ['wrapStrategy' => 'WRAP']);
        $last = (int) $this->sheets[$id]['properties']['gridProperties']['rowCount'];
        $this->formatRange($id, 7, $last, self::OPERATOR_COLUMN, self::OPERATOR_COLUMN + 1, ['verticalAlignment' => 'MIDDLE', 'wrapStrategy' => 'WRAP']);
    }

    private function validateLine(mixed $line): void
    {
        if (! is_array($line)) {
            throw new RuntimeException('Invalid source delivery record.');
        }
        foreach (['key', 'delivery_id', 'item_id', 'order_id', 'order_number', 'date', 'status', 'status_label', 'customer_name', 'phone', 'address', 'city', 'payment_code', 'payment_label', 'supplier_name', 'supplier_sku', 'product_name', 'qty', 'unit_sale_cents', 'customer_shipping_cents', 'first_line', 'active'] as $key) {
            if (! array_key_exists($key, $line)) {
                throw new RuntimeException('Source delivery record is missing a required field.');
            }
        }
        if (! preg_match('/^[1-9][0-9]*$/D', (string) $line['delivery_id']) || ! preg_match('/^[1-9][0-9]*$/D', (string) $line['item_id'])
            || $line['key'] !== 'delivery:'.$line['delivery_id'].':line:'.$line['item_id'] || ! isset(self::STATUS[$line['status']])
            || ! is_bool($line['first_line']) || ! is_bool($line['active']) || ! is_int($line['qty']) || ($line['active'] && $line['qty'] <= 0)
            || ! is_int($line['unit_sale_cents']) || $line['unit_sale_cents'] < 0
            || ! is_int($line['customer_shipping_cents']) || $line['customer_shipping_cents'] < 0) {
            throw new RuntimeException('Invalid source delivery identifier, status, quantity or amount.');
        }
        $this->serial($line['date']);
        if (array_key_exists('cash_received_cents', $line)
            && (! is_int($line['cash_received_cents']) || $line['cash_received_cents'] < 0
                || ($line['cash_received_cents'] !== 0 && (! $line['first_line'] || ! $line['active'] || $line['status'] !== 'delivered' || $line['payment_code'] !== 'cash')))) {
            throw new RuntimeException('Invalid delivered cash source amount.');
        }
    }

    private function index(): array
    {
        $index = [];
        foreach ($this->sheets as $id => $sheet) {
            if (! self::isManagedTitle($sheet['properties']['title'] ?? '')) {
                continue;
            }
            foreach ($sheet['rows'] ?? [] as $row => $values) {
                if ($row < 7 || ! isset($values[18])) {
                    continue;
                }
                $key = $values[18]['stringValue'] ?? null;
                if (! is_string($key) || ! preg_match('/^delivery:[1-9][0-9]*:line:[1-9][0-9]*$/D', $key)) {
                    throw new RuntimeException('Managed sheet contains an invalid or manually changed position ID.');
                }
                if (isset($index[$key])) {
                    throw new RuntimeException('Duplicate position ID in managed worksheets; no changes planned.');
                }
                $index[$key] = ['sheet' => (int) $id, 'row' => (int) $row];
            }
        }
        return $index;
    }

    private function deliveryId(string $key): string
    {
        return explode(':', $key)[1];
    }

    private function targetSheet(string $date): int
    {
        $title = self::MONTHS[(int) substr($date, 5, 2)].' '.substr($date, 0, 4);
        // Preserve the already-loaded 30 November historical/current sheet instead of duplicating it.
        foreach ($this->sheets as $id => $sheet) {
            if ($date === '2026-11-30' && $this->isLegacy((int) $id)) {
                return (int) $id;
            }
        }
        foreach ($this->sheets as $id => $sheet) {
            if ($sheet['properties']['title'] === $title) {
                if ($this->isLegacy((int) $id)) {
                    throw new RuntimeException('The historical November worksheet starts on 30 November only; earlier dates require a separate reviewed import.');
                }
                return (int) $id;
            }
        }
        return $this->newMonth($date, $title);
    }

    private function title(int $id): string
    {
        return $this->sheets[$id]['properties']['title'];
    }

    private function isLegacy(int $id): bool
    {
        return $id === self::LEGACY_ID || $this->title($id) === self::LEGACY;
    }

    private function orderDate(array $ref): string
    {
        $serial = $this->value($ref['sheet'], $ref['row'], 0);
        if (! is_int($serial) && ! is_float($serial)) {
            throw new RuntimeException('Existing delivery row has an invalid date.');
        }
        if ($serial < 35000 || $serial > 100000 || floor((float) $serial) !== (float) $serial) {
            throw new RuntimeException('Existing delivery date is invalid.');
        }
        return $this->dateFromSerial((int) $serial);
    }

    /** Read all complete day groups in sheet order without relying on fixed row numbers. */
    private function monthGroups(int $id): array
    {
        if ($this->isLegacy($id)) {
            throw new RuntimeException('The legacy date sheet uses its own layout.');
        }
        $rows = $this->sheets[$id]['rows'];
        ksort($rows);
        $groups = [];
        $open = null;
        $previousDay = null;
        $footerValueRow = 6;
        foreach ($rows as $r => $cells) {
            $r = (int) $r;
            if ($r < 7 || $r === $footerValueRow) {
                continue;
            }
            $isOrder = isset($cells[18]);
            if (! $isOrder && ($cells[1]['stringValue'] ?? '') === self::DAY_HEADER) {
                $serial = $cells[0]['numberValue'] ?? null;
                if ($open !== null || (! is_int($serial) && ! is_float($serial)) || $serial < 35000 || $serial > 100000 || floor((float) $serial) !== (float) $serial) {
                    throw new RuntimeException('Invalid day header or missing day subtotal; review before synchronization.');
                }
                $date = $this->dateFromSerial((int) $serial);
                $expectedTitle = self::MONTHS[(int) substr($date, 5, 2)].' '.substr($date, 0, 4);
                if (($previousDay !== null && $date <= $previousDay) || $expectedTitle !== $this->title($id)) {
                    throw new RuntimeException('Managed month day dates are duplicate, out of order or outside their month.');
                }
                $open = ['header' => $r, 'start' => $r + 1, 'date' => $date];
                continue;
            }
            if (! $isOrder && ($cells[0]['stringValue'] ?? '') === self::DAY_TOTAL) {
                if ($open === null || $r <= $open['start'] || (int) $this->value($id, $r + 1, 0) !== $this->serial($open['date'])) {
                    throw new RuntimeException('Invalid, orphaned or duplicate daily subtotal row.');
                }
                $footerValueRow = $r + 1;
                $previousDay = $open['date'];
                $groups[$previousDay] = $open + ['subtotal' => $r, 'value' => $footerValueRow];
                $open = null;
                continue;
            }
            if ($isOrder && ($open === null || (int) ($cells[0]['numberValue'] ?? 0) !== $this->serial($open['date']))) {
                throw new RuntimeException('An existing order row is outside its dated section; review before synchronization.');
            }
        }
        if ($open !== null) {
            throw new RuntimeException('Day subtotal missing from a managed month.');
        }
        return $groups;
    }

    private function group(int $id, string $date): array
    {
        $rows = $this->sheets[$id]['rows'];
        ksort($rows);
        if ($this->isLegacy($id)) {
            if ($date !== '2026-11-30') {
                throw new RuntimeException('Legacy worksheet only supports its original day.');
            }
            foreach ($rows as $r => $cells) {
                if ($r >= 7 && ($cells[0]['stringValue'] ?? '') === self::DAY_TOTAL) {
                    if ($r <= 7) {
                        throw new RuntimeException('Legacy daily footer changed.');
                    }
                    return ['start' => 7, 'subtotal' => (int) $r, 'value' => (int) $r + 1];
                }
            }
            throw new RuntimeException('Legacy day footer not found; no changes planned.');
        }
        $found = $this->monthGroups($id)[$date] ?? null;
        if ($found === null) {
            throw new RuntimeException('Expected day section missing; no changes planned.');
        }
        return $found;
    }

    private function insertRows(int $id, int $r, int $count): void
    {
        $gridSize = (int) $this->sheets[$id]['properties']['gridProperties']['rowCount'];
        if ($r - 1 + $count > $gridSize) {
            $extra = $r - 1 + $count - $gridSize;
            $this->requests[] = ['appendDimension' => ['sheetId' => $id, 'dimension' => 'ROWS', 'length' => $extra]];
            $this->sheets[$id]['properties']['gridProperties']['rowCount'] += $extra;
        }
        $this->requests[] = ['insertDimension' => ['range' => ['sheetId' => $id, 'dimension' => 'ROWS', 'startIndex' => $r - 1, 'endIndex' => $r - 1 + $count], 'inheritFromBefore' => true]];
        $this->changedReferences[$id] = true;
        $rows = [];
        foreach ($this->sheets[$id]['rows'] as $row => $values) {
            $rows[$row >= $r ? $row + $count : $row] = $values;
        }
        $this->sheets[$id]['rows'] = $rows;
        $notes = [];
        foreach ($this->sheets[$id]['notes'] ?? [] as $row => $values) {
            $notes[$row >= $r ? $row + $count : $row] = $values;
        }
        $this->sheets[$id]['notes'] = $notes;
        $this->sheets[$id]['properties']['gridProperties']['rowCount'] += $count;
        // Native Sheets tables may autofill values/formulas in any newly inserted row.
        // Explicitly clear the fresh range before writing its authoritative content.
        $this->forceClearFreshRows($id, $r, $count, (int) $this->sheets[$id]['properties']['gridProperties']['columnCount']);
    }

    private function forceClearFreshRows(int $id, int $row, int $count, int $width): void
    {
        $empty = array_fill(0, $width, new \stdClass());
        $this->requests[] = ['updateCells' => ['range' => $this->grid($id, $row, $row + $count - 1, 0, $width),
            'rows' => array_fill(0, $count, ['values' => $empty]), 'fields' => 'userEnteredValue']];
        for ($r = $row; $r < $row + $count; $r++) {
            for ($c = 0; $c < $width; $c++) {
                unset($this->sheets[$id]['rows'][$r][$c]);
            }
        }
    }

    private function insertOrderRow(int $id, string $date): int
    {
        $r = $this->group($id, $date)['subtotal'];
        $this->insertRows($id, $r, 1);
        $this->styleOrder($id, $r);
        return $r;
    }

    private function deleteRows(int $id, int $row, int $count): void
    {
        if ($count < 1 || $row < 7 || $row + $count - 1 > $this->sheets[$id]['properties']['gridProperties']['rowCount']) {
            throw new RuntimeException('Unsafe row deletion range; no changes planned.');
        }
        $this->requests[] = ['deleteDimension' => ['range' => ['sheetId' => $id, 'dimension' => 'ROWS', 'startIndex' => $row - 1, 'endIndex' => $row - 1 + $count]]];
        $this->changedReferences[$id] = true;
        $remaining = [];
        foreach ($this->sheets[$id]['rows'] as $r => $values) {
            if ($r < $row || $r >= $row + $count) {
                $remaining[$r >= $row + $count ? $r - $count : $r] = $values;
            }
        }
        $this->sheets[$id]['rows'] = $remaining;
        $remainingNotes = [];
        foreach ($this->sheets[$id]['notes'] ?? [] as $r => $values) {
            if ($r < $row || $r >= $row + $count) {
                $remainingNotes[$r >= $row + $count ? $r - $count : $r] = $values;
            }
        }
        $this->sheets[$id]['notes'] = $remainingNotes;
        $this->sheets[$id]['properties']['gridProperties']['rowCount'] -= $count;
    }

    /** Remove only records whose stable identity the source expressly verified as deleted. */
    private function deleteConfirmedOrders(array $confirmed): void
    {
        $byDate = [];
        foreach ($this->index() as $key => $ref) {
            if (isset($confirmed[$key])) {
                $byDate[$ref['sheet']][$this->orderDate($ref)][] = $ref['row'];
            }
        }
        foreach ($byDate as $id => $dates) {
            uasort($dates, static fn (array $a, array $b): int => max($b) <=> max($a));
            foreach ($dates as $date => $selected) {
                $group = $this->group($id, $date);
                rsort($selected, SORT_NUMERIC);
                foreach ($selected as $r) {
                    if ($r < $group['start'] || $r >= $group['subtotal']) {
                        throw new RuntimeException('Confirmed deleted order is outside its daily section; review before synchronization.');
                    }
                }
                // Retain a vacant slot until the cleanup pass can inspect expenses and notes.
                // Insert it after all selected rows so their physical positions stay stable.
                if (count($selected) === $group['subtotal'] - $group['start']) {
                    $this->insertRows($id, $group['subtotal'], 1);
                    $this->restoreVacantOrderRow($id, $group['subtotal'], $date);
                }
                foreach ($selected as $r) {
                    $this->deleteRows($id, $r, 1);
                    $this->stats['deleted']++;
                }
                $this->touch($id, $date);
            }
        }
    }

    private function hasEnteredValue(?array $cell): bool
    {
        return $cell !== null && ($cell['stringValue'] ?? null) !== '';
    }

    private function generatedShape(string $formula): string
    {
        return $this->formulaShape(str_replace('$', '', trim($formula)));
    }

    /** Exact known generated formula families, independent of shifted row references. */
    private function inheritedGeneratedFormula(?array $cell, int $col): bool
    {
        $formula = $cell['formulaValue'] ?? null;
        if (! is_string($formula)) {
            return false;
        }
        $shape = $this->generatedShape($formula);
        // Short mirror references are recognized only in their intended display columns.
        if (($col === 25 && $shape === '=R#') || ($col === 26 && $shape === '=Q#')) {
            return true;
        }
        if ($this->generatedShapes === null) {
            $forms = array_column($this->orderFormulaValues(10), 'formulaValue');
            $forms[] = $this->orderFormulaValues(10, true)[16]['formulaValue'];
            array_push($forms, ...array_column($this->orderFormulaValues(10, false, true), 'formulaValue'));
            $forms[] = $this->orderFormulaValues(10, true, true)[16]['formulaValue'];
            $forms[] = $this->unitSaleFormula(10, true);
            $forms[] = $this->realizationFormula(10, 'shipping');
            $forms[] = $this->realizationFormula(10, 'adjusted_unit');
            $forms[] = $this->visibleOrderCostFormula(10, false);
            $forms[] = $this->visibleOrderCostFormula(10, true);
            $forms[] = $this->visibleOrderCostFormula(10, true, true);
            $forms[] = '=IF(S10<>"",IF(ISNUMBER(Q10),Q10,""),"")';
            $forms[] = '=IF(S10<>"",L10,"")';
            $forms[] = '=IF(S10<>"",R10,"")';
            // Older Google table readiness formula with bounded ranges and order number.
            $forms[] = '=IF(NOT(OR(D10<>"",S10<>"")),"",IF(NOT(OR(K10="ჩასაბარებელი",K10="აღებულია",K10="ჩაბარებულია")),"არ ითვლება",IF(AND(ISNUMBER(Q10),COUNTIF(S7:S406,S10)=1,COUNTIFS(R7:R406,R10,T7:T406,1)=1),"მზადაა","შესავსებია")))';
            $lo = 8; $hi = 11; $v = 13;
            $status = 'K'.$lo.':K'.$hi;
            $sum = fn (string $c): string => implode('+', array_map(fn (string $s): string => 'SUMIFS('.$c.$lo.':'.$c.$hi.','.$status.',"'.$s.'")', self::ACTIVE));
            foreach (['T','O','P','Q','I','E','Y'] as $c) {
                $forms[] = '='.$sum($c);
            }
            $ready = 'COUNTIF(U'.$lo.':U'.$hi.',"შესავსებია")=0';
            $forms[] = '=IF('.$ready.','.$sum('P').',"")';
            $forms[] = '=IF('.$ready.','.$sum('Q').'-SUM(F'.$v.',J'.$v.',K'.$v.'),"")';
            $forms[] = '=SUMIFS(O'.$lo.':O'.$hi.','.$status.',"ჩაბარებულია")';
            $forms[] = '=O'.$v.'-R'.$v;
            $forms[] = '=SUM(G'.$v.',I'.$v.',F'.$v.',J'.$v.',K'.$v.')+'.$sum('Y');
            $forms[] = '=SUM(G'.$v.',I'.$v.',F'.$v.',J'.$v.',K'.$v.')+'.$sum('Y').'+AB'.$v;
            $forms[] = '=SUM(G'.$v.',I'.$v.',F'.$v.',J'.$v.',K'.$v.')+'.$sum('Y').'+M'.$v;
            $forms[] = $this->dailyCommissionFormula($lo, $hi);
            $forms[] = $this->dailyCommissionFormula($lo, $hi, true);
            $qty = 'E'.$lo.':E'.$hi;
            $eligible = implode('+', array_map(fn (string $s): string => '('.$status.'="'.$s.'")', self::ACTIVE));
            foreach (['G','H'] as $c) {
                $range = $c.$lo.':'.$c.$hi;
                $forms[] = '=SUMPRODUCT(IFERROR('.$range.'*'.$qty.',0),--ISNUMBER('.$range.'),--ISNUMBER('.$qty.'),IFERROR(--('.$range.'>=0),0),IFERROR(--('.$qty.'>0),0),'.$eligible.')';
                $forms[] = '=SUMPRODUCT(IFERROR('.$range.',0),--ISNUMBER('.$range.'),--ISNUMBER('.$qty.'),IFERROR(--('.$range.'>=0),0),IFERROR(--('.$qty.'>0),0),'.$eligible.')';
            }
            $cash = [];
            foreach (self::ACTIVE as $s) {
                $cash[] = 'SUMIFS(O'.$lo.':O'.$hi.',X'.$lo.':X'.$hi.',"cash",'.$status.',"'.$s.'")';
                foreach (['ადგილზე გადახდა','გადახდა ადგილზე','გადახდა კურიერთან'] as $label) {
                    $cash[] = 'SUMIFS(O'.$lo.':O'.$hi.',X'.$lo.':X'.$hi.',"",F'.$lo.':F'.$hi.',"'.$label.'",'.$status.',"'.$s.'")';
                }
            }
            $forms[] = '='.$cash[0];
            $forms[] = '='.$cash[0].'+'.$cash[4].'+'.$cash[8];
            $forms[] = ' ='.implode('+', $cash);
            $forms[] = $this->deliveredCashFormula($lo, $hi);
            $forms[] = $this->deliveredCashFormula($lo, $hi, true);
            $forms[] = $this->deliveredCashFormula($lo, $hi, false, true);
            $forms[] = $this->cashDueFormula($lo, $hi);
            $this->generatedShapes = array_fill_keys(array_map(fn (string $f): string => $this->generatedShape($f), $forms), true);
        }
        return isset($this->generatedShapes[$shape]);
    }

    private function separateSummaryHasManualExpense(string $date): bool
    {
        $summary = self::DECEMBER_SUMMARY;
        if (! str_starts_with($date, '2026-12-') || ! isset($this->sheets[$summary])) {
            return false;
        }
        $r = $this->decemberSummaryDateRows($summary)[$date] ?? null;
        if ($r === null) {
            return false;
        }
        if (! empty($this->sheets[$summary]['notes'][$r])) {
            return true;
        }
        foreach ($this->sheets[$summary]['rows'][$r] ?? [] as $c => $cell) {
            if ($c === 14 && $this->isDecemberCommissionLink($cell)) {
                continue;
            }
            if ($c > 13 && $this->hasEnteredValue($cell)) {
                return true;
            }
        }
        foreach ([7 => 'J', 8 => 'K', 9 => 'F'] as $c => $canonicalCol) {
            $cell = $this->cell($summary, $r, $c);
            if ($this->hasEnteredValue($cell)) {
                $formula = $cell['formulaValue'] ?? null;
                if (! is_string($formula) || $this->formulaShape(str_replace('$', '', $formula)) !== $this->formulaShape("='დეკემბერი 2026'!".$canonicalCol.'1')) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Formula-only vacant order slots do not count as historical manual data. */
    private function dayHasOrderOrUserInput(int $id, string $date, array $group): bool
    {
        for ($r = $group['header']; $r <= $group['value']; $r++) {
            if (! empty($this->sheets[$id]['notes'][$r])) {
                return true;
            }
        }
        for ($r = $group['start']; $r < $group['subtotal']; $r++) {
            foreach ($this->sheets[$id]['rows'][$r] ?? [] as $c => $cell) {
                if (! $this->hasEnteredValue($cell)) {
                    continue;
                }
                if ($c === 0 && (int) ($cell['numberValue'] ?? 0) === $this->serial($date)) {
                    continue;
                }
                if ($this->inheritedGeneratedFormula($cell, $c)) {
                    continue;
                }
                return true; // Real stable ID, literal note, manual cost, or other meaningful value.
            }
        }
        foreach ($this->sheets[$id]['rows'][$group['header']] ?? [] as $c => $cell) {
            if (! in_array($c, [0, 1], true) && $this->hasEnteredValue($cell) && ! $this->inheritedGeneratedFormula($cell, $c)) {
                return true;
            }
        }
        $labels = [0 => [self::DAY_TOTAL], 1 => ['შეკვეთები'], 2 => ['რეალიზაცია','ნაღდი / ადგილზე'], 3 => ['შესყიდვის ხარჯი','ჩაბარებული რეალიზაცია'], 4 => ['კურიერი','რაოდენობა'], 5 => ['სხვა ხარჯი'], 6 => ['მოგება','შესყიდვის ჯამი'], 7 => ['ჩაბარებული რეალიზაცია','გაყიდვის ჯამი'], 8 => ['ნაღდი / ადგილზე','კურიერი'], 9 => ['საწვავი / მძღოლი'], 10 => ['რეკლამა / ბუსტი'], self::OPERATOR_COLUMN => [self::AGENT_COMMISSION], 14 => ['რეალიზაცია'], 15 => ['შესყიდვის ხარჯი'], 16 => ['მოგება','მოგება (მიმდინარე)'], 17 => ['სრული ხარჯი'], 25 => ['სრული ხარჯი'], 26 => ['მოგება (მიმდინარე)'], 27 => [self::AGENT_COMMISSION]];
        foreach ($this->sheets[$id]['rows'][$group['subtotal']] ?? [] as $c => $cell) {
            if ($this->hasEnteredValue($cell) && ! in_array($cell['stringValue'] ?? null, $labels[$c] ?? [], true) && ! $this->inheritedGeneratedFormula($cell, $c)) {
                return true;
            }
        }
        foreach ($this->sheets[$id]['rows'][$group['value']] ?? [] as $c => $cell) {
            if (! $this->hasEnteredValue($cell) || $this->inheritedGeneratedFormula($cell, $c)) {
                continue;
            }
            // A dated numeric footer cell and typed test values in computed columns
            // are not manual expenses. Unknown formulas and F/J/K literals are.
            if ($c === 0 && (int) ($cell['numberValue'] ?? 0) === $this->serial($date)) {
                continue;
            }
            if (in_array($c, [1, 2, 3, 4, 6, 7, 8, 14, 15, 16, 17, 25, 26], true) && ! isset($cell['formulaValue'])) {
                continue;
            }
            if ($this->hasEnteredValue($cell)) {
                return true; // F/J/K manual expenses or other user data, including entered zero.
            }
        }
        return $this->separateSummaryHasManualExpense($date);
    }

    private function cleanupUnusedDays(): void
    {
        foreach ($this->sheets as $id => $sheet) {
            if (! self::isManagedTitle($sheet['properties']['title'] ?? '') || $this->isLegacy($id)) {
                continue;
            }
            // Descending groups keep all earlier row references valid. Remove the
            // deleted day's preceding blank separator too (including inherited junk).
            $groups = array_values($this->monthGroups($id));
            for ($i = count($groups) - 1; $i >= 0; $i--) {
                $group = $groups[$i];
                $date = $group['date'];
                if ($this->dayHasOrderOrUserInput($id, $date, $group)) {
                    continue;
                }
                $start = $group['header'];
                $previousEnd = $i === 0 ? 6 : $groups[$i - 1]['value'];
                while ($start > $previousEnd + 1 && $this->isBlankSpacerRow($id, $start - 1)) {
                    $start--;
                    $this->stats['spacers_removed']++;
                }
                $this->deleteRows($id, $start, $group['value'] - $start + 1);
                $this->removedDays[$id][$date] = true;
                $this->touch($id, $date);
                $this->stats['removed_days']++;
            }
        }
    }

    /** Remove only recognizable autofill formulas outside their intended order/footer cells. */
    private function clearInheritedGroupJunk(): void
    {
        foreach ($this->sheets as $id => $sheet) {
            if (! self::isManagedTitle($sheet['properties']['title'] ?? '') || $this->isLegacy($id)) {
                continue;
            }
            foreach ($this->monthGroups($id) as $date => $group) {
                $rows = [$group['header'] => [], $group['subtotal'] => []];
                $footerCols = [1, 2, 3, 4, 6, 7, 8, self::OPERATOR_COLUMN];
                if ($this->alignedFooter($id, $group['subtotal'])) {
                    array_push($footerCols, 14, 15, 16, 17, 25, 26);
                }
                if ($this->value($id, $group['subtotal'], 27) === self::AGENT_COMMISSION) {
                    $footerCols[] = 27; // Let the migration validate and remove the old formula.
                }
                $rows[$group['value']] = $footerCols;
                for ($r = $group['start']; $r < $group['subtotal']; $r++) {
                    if (! isset($this->sheets[$id]['rows'][$r][18])) {
                        $rows[$r] = [];
                    }
                }
                foreach ($rows as $r => $intended) {
                    $clear = [];
                    foreach ($this->sheets[$id]['rows'][$r] ?? [] as $c => $cell) {
                        if (! in_array($c, $intended, true) && $this->inheritedGeneratedFormula($cell, $c)) {
                            $clear[$c] = null;
                        }
                    }
                    if ($clear !== []) {
                        $this->writeValues($id, $r, $clear);
                        $this->touch($id, $date);
                    }
                }
            }
        }
    }

    private function isBlankSpacerRow(int $id, int $row): bool
    {
        if (! empty($this->sheets[$id]['notes'][$row])) {
            return false;
        }
        foreach ($this->sheets[$id]['rows'][$row] ?? [] as $col => $cell) {
            if ($this->hasEnteredValue($cell) && ! $this->inheritedGeneratedFormula($cell, $col)) {
                return false;
            }
        }
        return true;
    }

    private function styleSpacerRow(int $id, int $row): void
    {
        $this->forceClearFreshRows($id, $row, 1, (int) $this->sheets[$id]['properties']['gridProperties']['columnCount']);
        $this->rowHeight($id, $row, 32);
        $this->formatRange($id, $row, $row, 0, self::DISPLAY_COLS, ['backgroundColor' => $this->color(255, 255, 255), 'textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 10], 'verticalAlignment' => 'MIDDLE']);
        $this->requests[] = ['setDataValidation' => ['range' => $this->grid($id, $row, $row, 0, self::COLS)]];
    }

    /** Keep a single visual separator outside the real order and footer rows. */
    private function normalizeDaySpacers(): void
    {
        foreach ($this->sheets as $id => $sheet) {
            if (! self::isManagedTitle($sheet['properties']['title'] ?? '') || $this->isLegacy($id)) {
                continue;
            }
            $groups = array_values($this->monthGroups($id));
            if ($groups === []) {
                continue;
            }
            $isCurrentLayout = isset($this->touched[$id]);
            foreach ($groups as $group) {
                $isCurrentLayout = $isCurrentLayout || $this->alignedFooter($id, $group['subtotal']);
            }
            if (! $isCurrentLayout) {
                continue;
            }
            // Working from bottom to top leaves earlier precomputed group positions stable.
            for ($i = count($groups) - 1; $i > 0; $i--) {
                $left = $groups[$i - 1];
                $right = $groups[$i];
                $blank = [];
                for ($r = $left['value'] + 1; $r < $right['header']; $r++) {
                    if ($this->isBlankSpacerRow($id, $r)) {
                        $blank[] = $r;
                    }
                }
                if ($blank === []) {
                    $this->insertRows($id, $right['header'], 1);
                    $this->styleSpacerRow($id, $right['header']);
                    $this->stats['spacers_added']++;
                    $this->touch($id, $left['date']);
                    $this->touch($id, $right['date']);
                } elseif (count($blank) > 1) {
                    $keep = array_shift($blank);
                    rsort($blank, SORT_NUMERIC);
                    foreach ($blank as $row) {
                        $this->deleteRows($id, $row, 1);
                        $this->stats['spacers_removed']++;
                    }
                    $this->styleSpacerRow($id, $keep);
                    $this->touch($id, $left['date']);
                    $this->touch($id, $right['date']);
                } elseif (! empty($this->sheets[$id]['rows'][$blank[0]])) {
                    // The only intended separator contains inherited generated junk.
                    $this->styleSpacerRow($id, $blank[0]);
                    $this->touch($id, $left['date']);
                    $this->touch($id, $right['date']);
                }
            }
            // A removed first day can leave a leading separator. Compact only if
            // every row before the first remaining group is demonstrably empty.
            if (isset($this->removedDays[$id])) {
                $first = array_values($this->monthGroups($id))[0];
                $leading = $first['header'] - 7;
                if ($leading > 0) {
                    $safe = true;
                    for ($r = 7; $r < $first['header']; $r++) {
                        $safe = $safe && $this->isBlankSpacerRow($id, $r);
                    }
                    if ($safe) {
                        $this->deleteRows($id, 7, $leading);
                        $this->stats['spacers_removed'] += $leading;
                        $this->touch($id, $first['date']);
                    }
                }
            }
        }
    }

    private function cutRow(array $from, array $to): void
    {
        $this->requests[] = ['cutPaste' => ['source' => $this->grid($from['sheet'], $from['row'], $from['row'], 0, self::COLS),
            'destination' => ['sheetId' => $to['sheet'], 'rowIndex' => $to['row'] - 1, 'columnIndex' => 0], 'pasteType' => 'PASTE_NORMAL']];
        $this->changedReferences[$from['sheet']] = $this->changedReferences[$to['sheet']] = true;
        for ($col = 0; $col < self::COLS; $col++) {
            if (isset($this->sheets[$from['sheet']]['rows'][$from['row']][$col])) {
                $this->sheets[$to['sheet']]['rows'][$to['row']][$col] = $this->sheets[$from['sheet']]['rows'][$from['row']][$col];
                unset($this->sheets[$from['sheet']]['rows'][$from['row']][$col]);
            } else {
                unset($this->sheets[$to['sheet']]['rows'][$to['row']][$col]);
            }
            if (isset($this->sheets[$from['sheet']]['notes'][$from['row']][$col])) {
                $this->sheets[$to['sheet']]['notes'][$to['row']][$col] = $this->sheets[$from['sheet']]['notes'][$from['row']][$col];
                unset($this->sheets[$from['sheet']]['notes'][$from['row']][$col]);
            }
        }
    }

    private function restoreVacantOrderRow(int $id, int $row, string $date): void
    {
        $this->styleOrder($id, $row);
        $this->forceClearFreshRows($id, $row, 1, self::COLS);
        $this->writeValues($id, $row, [0 => $this->number($this->serial($date))]);
    }

    private function sourceValues(int $id, array $line): array
    {
        $text = fn ($v) => $this->text((string) ($v ?? ''));
        $status = self::STATUS[$line['status']];
        if ($line['status'] === 'inactive' && in_array($line['status_label'], ['დაბრუნებულია', 'არააქტიურია', 'ამოღებულია'], true)) {
            $status = $line['status_label'];
        }
        if (! $line['active'] && in_array($status, self::ACTIVE, true)) {
            $status = 'არააქტიურია';
        }
        // The source's customerAddress() already combines city and address when needed.
        $address = trim((string) $line['address']) ?: trim((string) $line['city']);
        $productSku = trim((string) ($line['product_sku'] ?? ''));
        $product = trim((string) $line['product_name'])."\nპროდუქტის SKU: "
            .($productSku !== '' ? $productSku : 'არ არის მითითებული');
        $values = [0 => $this->number($this->serial($line['date'])), 1 => $text($line['customer_name']), 2 => $text($line['phone']),
            3 => $text($product), 4 => $this->number($line['qty']), 5 => $text($line['payment_label']),
            9 => $text($address), 10 => $text($status), 11 => $text($line['supplier_name']),
            13 => $line['first_line'] ? $this->number($line['customer_shipping_cents'] / 100) : null,
            17 => $text($line['order_number']), 18 => $text($line['key']), 19 => $this->number($line['first_line'] ? 1 : 0),
            21 => $this->number($line['unit_sale_cents'] / 100), 23 => $text($line['payment_code'])];
        // Older source callers leave this blank and use the explicitly unconfirmed
        // product-plus-customer-shipping fallback in the cash subtotal only.
        $values[self::CASH_COLUMN] = array_key_exists('cash_received_cents', $line)
            ? $this->number($line['cash_received_cents'] / 100) : null;
        $header = $this->value($id, 6, self::OPERATOR_COLUMN);
        if ($header === self::OPERATOR_HEADER && ! $this->isLegacy($id)) {
            $operator = trim((string) ($line['operator_name'] ?? ''));
            $values[self::OPERATOR_COLUMN] = $operator === '' ? null : $this->text($operator);
        } elseif ($this->isLegacy($id) || $header === null || $header === '') {
            $values[self::OPERATOR_COLUMN] = $text($line['supplier_sku']);
        }

        return $values;
    }

    private function writeSource(int $id, int $row, array $line, bool $freshRow = false): bool
    {
        $values = $this->sourceValues($id, $line);
        $productChanged = ! $this->sameCell($this->cell($id, $row, 3), $values[3]);
        if (! $this->sameCell($this->cell($id, $row, 10), $values[10]) && ! in_array($values[10]['stringValue'], array_merge(self::ACTIVE, ['გაუქმებულია', 'შეჩერებულია']), true)) {
            $this->setOrderValidation($id, $row);
        }
        $changed = $this->writeValues($id, $row, $values);
        if ($productChanged || $freshRow) {
            $this->textLayoutKeys[$line['key']] = true;
        }
        return $changed;
    }

    /** Align source-managed order text without overwriting human colors, notes or validation. */
    private function styleManagedOrderText(): void
    {
        if ($this->textLayoutKeys === []) {
            return;
        }
        $index = $this->index();
        $bySheet = [];
        foreach (array_keys($this->textLayoutKeys) as $key) {
            if (isset($index[$key])) {
                $ref = $index[$key];
                $bySheet[$ref['sheet']][$ref['row']] = true;
            }
        }
        foreach ($bySheet as $id => $rows) {
            $id = (int) $id;
            $operatorVisible = ! $this->isLegacy($id) && $this->value($id, 6, self::OPERATOR_COLUMN) === self::OPERATOR_HEADER;
            $widths = [1 => 160, 2 => 135, 3 => 330, 5 => 160, 9 => 240, 10 => 160, 27 => 145, 28 => 165];
            if ($operatorVisible) {
                $widths[self::OPERATOR_COLUMN] = 145;
            }
            foreach ($widths as $col => $width) {
                $this->requests[] = ['updateDimensionProperties' => [
                    'range' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => $col, 'endIndex' => $col + 1],
                    'properties' => ['pixelSize' => $width], 'fields' => 'pixelSize',
                ]];
            }
            $ranges = [[1, 4], [5, 6], [9, 11], [27, 29]];
            if ($operatorVisible) {
                $ranges[] = [self::OPERATOR_COLUMN, self::OPERATOR_COLUMN + 1];
            }
            $format = ['horizontalAlignment' => 'LEFT', 'verticalAlignment' => 'MIDDLE', 'wrapStrategy' => 'WRAP'];
            $rowNumbers = array_keys($rows);
            sort($rowNumbers, SORT_NUMERIC);
            $runs = [];
            foreach ($rowNumbers as $row) {
                $last = array_key_last($runs);
                if ($last !== null && $runs[$last][1] + 1 === $row) {
                    $runs[$last][1] = $row;
                } else {
                    $runs[] = [$row, $row];
                }
            }
            foreach ($runs as [$from, $to]) {
                foreach ($ranges as [$left, $right]) {
                    $this->formatRange($id, $from, $to, $left, $right, $format);
                }
            }
            // Measure mirror text from its source, not the formula displayed in the mirror cell.
            $textColumns = [1 => 22, 2 => 18, 3 => 42, 5 => 22, 9 => 32, 10 => 22, 11 => 20, 17 => 23];
            if ($operatorVisible) {
                $textColumns[self::OPERATOR_COLUMN] = 20;
            }
            foreach ($rowNumbers as $row) {
                $lines = 2;
                foreach ($textColumns as $col => $characters) {
                    $wrapped = 0;
                    foreach (preg_split('/\R/u', (string) $this->value($id, $row, $col)) ?: [''] as $text) {
                        $wrapped += max(1, (int) ceil(mb_strlen($text) / $characters));
                    }
                    $lines = max($lines, $wrapped);
                }
                $height = max(60, $lines * 16 + 12);
                $this->rowHeight($id, $row, min(100, $height));
                if ($height > 100) {
                    // Native fitting lets unusually long wrapped text remain readable without truncation.
                    $this->requests[] = ['autoResizeDimensions' => ['dimensions' => [
                        'sheetId' => $id, 'dimension' => 'ROWS', 'startIndex' => $row - 1, 'endIndex' => $row,
                    ]]];
                }
            }
        }
    }

    private function cashDueFormula(int $lo, int $hi): string
    {
        $range = static fn (string $column): string => $column.$lo.':'.$column.$hi;
        $cash = '(('.$range('X').'="cash")+(('.$range('X').'="")*(('.$range('F').'="ადგილზე გადახდა")+('.$range('F').'="გადახდა ადგილზე")+('.$range('F').'="გადახდა კურიერთან")))>0)';
        $pending = '(('.$range('K').'="ჩასაბარებელი")+('.$range('K').'="აღებულია"))';
        // Visible H is the product line total. Upcoming cash excludes customer
        // shipping; delivered receipts retain their existing independent calculation.
        $planned = 'SUMPRODUCT(IFERROR('.$range('H').',0),--ISNUMBER('.$range('H').'),--IFERROR('.$range('H').'>=0,FALSE),'.$pending.',--'.$cash.')';

        return '=ROUND(('.substr($this->deliveredCashFormula($lo, $hi), 1).')+'.$planned.',2)';
    }

    private function deliveredCashFormula(int $lo, int $hi, bool $legacyGross = false, bool $legacyUnit = false): string
    {
        $range = static fn (string $column): string => $column.$lo.':'.$column.$hi;
        $cash = '(('.$range('X').'="cash")+(('.$range('X').'="")*(('.$range('F').'="ადგილზე გადახდა")+('.$range('F').'="გადახდა ადგილზე")+('.$range('F').'="გადახდა კურიერთან")))>0)';
        // AD remains the exact gross receipt once. Company cash excludes the
        // customer's shipping N; manual courier expenses never enter this formula.
        $fallback = 'SUMPRODUCT(IFERROR('.$range('H').($legacyGross || $legacyUnit ? '*'.$range('E') : '').',0)'.($legacyGross ? '+IFERROR('.$range('N').',0)' : '').','
            .'--('.$range('K').'="ჩაბარებულია"),1-ISNUMBER('.$range('AD').'),--'.$cash.')';
        $actual = $legacyGross ? 'SUMIFS('.$range('AD').','.$range('K').',"ჩაბარებულია")'
            : 'SUMPRODUCT(IFERROR('.$range('AD').'-'.$range('N').',0),--ISNUMBER('.$range('AD').'),--IFERROR('.$range('AD').'-'.$range('N').'>0,FALSE),--('.$range('K').'="ჩაბარებულია"))';

        return $legacyGross ? '='.$actual.'+'.$fallback : '=ROUND('.$actual.'+'.$fallback.',2)';
    }

    private function unitSaleFormula(int $r, bool $oldAdjustedUnit = false, bool $legacyUnit = false): string
    {
        return $oldAdjustedUnit
            ? '=IF(AND(ISNUMBER(V'.$r.'),V'.$r.'>=0,ISNUMBER(W'.$r.')),V'.$r.'*(1+W'.$r.'),"")'
            : ($legacyUnit ? '=IF(AND(ISNUMBER(V'.$r.'),V'.$r.'>=0),V'.$r.',"")'
                : '=IF(AND(ISNUMBER(V'.$r.'),V'.$r.'>=0,ISNUMBER(E'.$r.'),E'.$r.'>0),ROUND(V'.$r.'*E'.$r.',2),"")');
    }

    private function realizationFormula(int $r, ?string $legacyMode = null): string
    {
        $active = 'OR(K'.$r.'="ჩასაბარებელი",K'.$r.'="აღებულია",K'.$r.'="ჩაბარებულია")';
        $present = 'OR(D'.$r.'<>"",S'.$r.'<>"")';
        $base = 'AND(ISNUMBER(A'.$r.'),R'.$r.'<>"",S'.$r.'<>"",ISNUMBER(H'.$r.'),H'.$r.'>=0,ISNUMBER(E'.$r.'),E'.$r.'>0,ISNUMBER(T'.$r.'),OR(T'.$r.'=1,T'.$r.'=0)';
        // N is retained as source metadata only. H is the raw site unit price. The
        // installment markup W belongs to accounting realization O, never visible H.
        $withMarkup = $legacyMode === null || $legacyMode === 'unit';
        $core = $base.($legacyMode === 'shipping' ? ',IF(T'.$r.'=1,AND(ISNUMBER(N'.$r.'),N'.$r.'>=0),N'.$r.'="")' : ($withMarkup ? ',ISNUMBER(W'.$r.'),W'.$r.'>=0' : '')).')';
        $amount = 'ROUND(H'.$r.($legacyMode === null ? '' : '*E'.$r).($withMarkup ? '*(1+W'.$r.')' : '').',2)'.($legacyMode === 'shipping' ? '+IF(T'.$r.'=1,N'.$r.',0)' : '');
        return '=IF(AND('.$present.','.$active.','.$core.'),'.$amount.',"")';
    }

    private function agentCommission(string $unitPrice, string $quantity, bool $legacyUnit = false): string
    {
        return 'ROUND('.$unitPrice.($legacyUnit ? '*'.$quantity : '').'*'.self::AGENT_RATE.',2)';
    }

    private function dailyCommissionFormula(int $lo, int $hi, bool $legacyUnit = false): string
    {
        $status = 'K'.$lo.':K'.$hi;
        $eligible = implode('+', array_map(fn (string $s): string => '('.$status.'="'.$s.'")', self::ACTIVE));
        $price = 'H'.$lo.':H'.$hi;
        $quantity = 'E'.$lo.':E'.$hi;
        $commission = $this->agentCommission($price, $quantity, $legacyUnit);
        return '=SUMPRODUCT(IFERROR('.$commission.',0),--ISNUMBER('.$price.'),--ISNUMBER('.$quantity.'),'
            .'IFERROR(--('.$price.'>=0),0),IFERROR(--('.$quantity.'>0),0),'.$eligible.')';
    }

    private function orderCourierAndOther(int $r): string
    {
        return 'IF(T'.$r.'=1,IF(ISNUMBER(I'.$r.'),I'.$r.',0)+IF(ISNUMBER(Y'.$r.'),Y'.$r.',0),0)';
    }

    private function visibleOrderCostFormula(int $r, bool $includeCommission, bool $legacyUnit = false): string
    {
        $commission = $includeCommission ? '+'.$this->agentCommission('H'.$r, 'E'.$r, $legacyUnit) : '';
        return '=IF(ISNUMBER(P'.$r.'),P'.$r.'+'.$this->orderCourierAndOther($r).$commission.',"")';
    }

    private function orderFormulaValues(int $r, bool $includeCommission = false, bool $legacyUnit = false): array
    {
        $active = 'OR(K'.$r.'="ჩასაბარებელი",K'.$r.'="აღებულია",K'.$r.'="ჩაბარებულია")';
        $present = 'OR(D'.$r.'<>"",S'.$r.'<>"")';
        $purchase = 'AND(ISNUMBER(G'.$r.'),G'.$r.'>=0,ISNUMBER(E'.$r.'),E'.$r.'>0)';
        $courier = 'IF(T'.$r.'=1,AND(OR(I'.$r.'="",AND(ISNUMBER(I'.$r.'),I'.$r.'>=0)),OR(Y'.$r.'="",AND(ISNUMBER(Y'.$r.'),Y'.$r.'>=0))),AND(I'.$r.'="",Y'.$r.'=""))';
        $commission = $includeCommission ? '-'.$this->agentCommission('H'.$r, 'E'.$r, $legacyUnit) : '';
        return [
            7 => $this->formula($this->unitSaleFormula($r, false, $legacyUnit)),
            14 => $this->formula($this->realizationFormula($r, $legacyUnit ? 'unit' : null)),
            15 => $this->formula('=IF(AND('.$present.','.$active.','.$purchase.'),G'.$r.($legacyUnit ? '*E'.$r : '').',"")'),
            16 => $this->formula('=IF(AND(ISNUMBER(O'.$r.'),ISNUMBER(P'.$r.'),'.$courier.'),O'.$r.'-P'.$r.'-'.$this->orderCourierAndOther($r).$commission.',"")'),
            20 => $this->formula('=IF(NOT('.$present.'),"",IF(NOT('.$active.'),"არ ითვლება",IF(AND(ISNUMBER(Q'.$r.'),COUNTIF($S:$S,S'.$r.')=1,COUNTIFS($S:$S,LEFT(S'.$r.',FIND(":line:",S'.$r.')-1)&":line:*",$T:$T,1)=1),"მზადაა","შესავსებია")))'),
            22 => $this->formula('=IF(OR(X'.$r.'<>"",F'.$r.'<>""),IF(OR(X'.$r.'="credo_installment",AND(X'.$r.'="",F'.$r.'="Credo ონლაინ განვადება")),10%,IF(OR(X'.$r.'="bog_installment",X'.$r.'="tbc_installment",AND(X'.$r.'="",OR(F'.$r.'="საქართველოს ბანკის ონლაინ განვადება",F'.$r.'="TBC ბანკის ონლაინ განვადება"))),5%,0%)),"")'),
        ];
    }

    private function writeOrderFormulas(int $id, int $r): void
    {
        $this->writeValues($id, $r, $this->orderFormulaValues($r, ! $this->isLegacy($id)));
    }

    /** Ignore row numbers only when recognizing our old generated formula structure. */
    private function formulaShape(string $formula): string
    {
        return preg_replace('/\b([A-Z]{1,3})\$?[0-9]+\b/', '$1#', $formula) ?? $formula;
    }

    private function healOrderFormulas(): void
    {
        foreach ($this->index() as $ref) {
            $id = $ref['sheet'];
            $row = $ref['row'];
            $includeCommission = ! $this->isLegacy($id);
            $expected = $this->orderFormulaValues($row, $includeCommission);
            if ($this->isLegacy($id)) {
                foreach ($expected as $col => $desired) {
                    $current = $this->cell($id, $row, $col)['formulaValue'] ?? null;
                    // The older manually established worksheet can have its own legitimate
                    // formulas. Restore missing/literal cells and recognizable generated
                    // formulas, but never replace an unrelated historical formula blindly.
                    $recognized = [$this->formulaShape($desired['formulaValue'])];
                    $recognized[] = $this->formulaShape($this->orderFormulaValues($row, $includeCommission, true)[$col]['formulaValue']);
                    if ($col === 7) {
                        $recognized[] = $this->formulaShape($this->unitSaleFormula($row, true));
                    } elseif ($col === 14) {
                        $recognized[] = $this->formulaShape($this->realizationFormula($row, 'shipping'));
                        $recognized[] = $this->formulaShape($this->realizationFormula($row, 'adjusted_unit'));
                    }
                    if (is_string($current) && ! in_array($this->formulaShape($current), $recognized, true)) {
                        unset($expected[$col]);
                    }
                }
            }
            // The visible tail is display-only. Canonical source and finance columns stay fixed.
            $expected[25] = $this->formula($this->visibleOrderCostFormula($row, $includeCommission));
            $expected[26] = $this->formula('=IF(S'.$row.'<>"",IF(ISNUMBER(Q'.$row.'),Q'.$row.',""),"")');
            $expected[27] = $this->formula('=IF(S'.$row.'<>"",L'.$row.',"")');
            $expected[28] = $this->formula('=IF(S'.$row.'<>"",R'.$row.',"")');
            $this->writeValues($id, $row, $expected);
        }
    }

    private function touch(int $id, string $date): void
    {
        $this->touched[$id][$date] = true;
    }

    private function alignedFooter(int $id, int $header): bool
    {
        $markers = [8 => ['კურიერი'], 14 => ['რეალიზაცია'], 15 => ['შესყიდვის ხარჯი'], 16 => ['მოგება', 'მოგება (მიმდინარე)']];
        $matched = 0;
        foreach ($markers as $col => $labels) {
            if (in_array($this->value($id, $header, $col), $labels, true)) {
                $matched++;
            }
        }
        if ($matched === 0) {
            return false; // Backwards compatibility with the previous horizontal footer.
        }
        if ($matched !== count($markers)) {
            throw new RuntimeException('Partially aligned daily footer; review header labels before synchronization.');
        }
        return true;
    }

    private function refreshDay(int $id, string $date): void
    {
        $group = $this->group($id, $date);
        $lo = $group['start'];
        $hi = $group['subtotal'] - 1;
        $v = $group['value'];
        $head = $group['subtotal'];
        $commissionColumn = self::OPERATOR_COLUMN;
        $commissionFormula = $this->dailyCommissionFormula($lo, $hi);
        $label = $this->value($id, $head, $commissionColumn);
        if ($label !== self::AGENT_COMMISSION) {
            if (($label !== null && $label !== '') || $this->hasEnteredValue($this->cell($id, $v, $commissionColumn))) {
                throw new RuntimeException('A daily commission total would replace an existing entry; review the footer.');
            }
            $this->writeValues($id, $head, [$commissionColumn => $this->text(self::AGENT_COMMISSION)]);
            $this->styleDailyCommission($id, $head, $v);
        }
        if ($this->value($id, $head, 27) === self::AGENT_COMMISSION) {
            $old = $this->cell($id, $v, 27);
            if ($this->hasEnteredValue($old) && $this->generatedShape($old['formulaValue'] ?? '') !== $this->generatedShape($commissionFormula)) {
                throw new RuntimeException('The previous commission cell contains an unexpected entry; review the footer.');
            }
            $this->writeValues($id, $head, [27 => null]);
            $this->writeValues($id, $v, [27 => null]);
        }
        $commission = $this->formula($commissionFormula);
        $statusRange = 'K'.$lo.':K'.$hi;
        $sumActive = fn (string $col): string => implode('+', array_map(fn (string $s): string => 'SUMIFS('.$col.$lo.':'.$col.$hi.','.$statusRange.',"'.$s.'")', self::ACTIVE));
        $ready = 'COUNTIF(U'.$lo.':U'.$hi.',"შესავსებია")=0';
        $cash = $this->cashDueFormula($lo, $hi);
        // F/J/K are direct, yellow manual daily inputs. Never write them through the synchronization.
        if ($this->alignedFooter($id, $group['subtotal'])) {
            $needsVisualUpgrade = $this->value($id, $head, 16) !== 'მოგება (მიმდინარე)' || $this->value($id, $head, 17) !== 'სრული ხარჯი';
            if ($needsVisualUpgrade) {
                $this->writeValues($id, $head, [16 => $this->text('მოგება (მიმდინარე)'), 17 => $this->text('სრული ხარჯი')]);
                $this->styleAlignedFooterExtension($id, $head, $v);
            }
            if ($this->value($id, $head, 25) !== 'სრული ხარჯი' || $this->value($id, $head, 26) !== 'მოგება (მიმდინარე)') {
                $this->writeValues($id, $head, [25 => $this->text('სრული ხარჯი'), 26 => $this->text('მოგება (მიმდინარე)')]);
                $this->styleVisibleCostFooter($id, $head, $v);
            }
            // Sum the manual unit purchase price x current quantity directly. A missing or
            // accidentally overwritten computed purchase cell must not affect the running sum.
            $purchaseRange = 'G'.$lo.':G'.$hi;
            $saleRange = 'H'.$lo.':H'.$hi;
            $qtyRange = 'E'.$lo.':E'.$hi;
            $eligible = implode('+', array_map(fn (string $s): string => '('.$statusRange.'="'.$s.'")', self::ACTIVE));
            $runningUnitSum = static fn (string $range): string => 'SUMPRODUCT(IFERROR('.$range.',0),--ISNUMBER('.$range.'),--ISNUMBER('.$qtyRange.'),IFERROR(--('.$range.'>=0),0),IFERROR(--('.$qtyRange.'>0),0),'.$eligible.')';
            $values = [1 => $this->formula('='.$sumActive('T')),
                2 => $this->formula($cash),
                3 => $this->formula('=SUMIFS(O'.$lo.':O'.$hi.','.$statusRange.',"ჩაბარებულია")'),
                4 => $this->formula('='.$sumActive('E')),
                6 => $this->formula('='.$runningUnitSum($purchaseRange)),
                7 => $this->formula('='.$runningUnitSum($saleRange)),
                8 => $this->formula('='.$sumActive('I')),
                14 => $this->formula('='.$sumActive('O')),
                15 => $this->formula('=IF('.$ready.','.$sumActive('P').',"")'),
                16 => $this->formula('=O'.$v.'-R'.$v),
                17 => $this->formula('=SUM(G'.$v.',I'.$v.',F'.$v.',J'.$v.',K'.$v.')+'.$sumActive('Y').'+M'.$v),
                25 => $this->formula('=R'.$v),
                26 => $this->formula('=Q'.$v),
                $commissionColumn => $commission];
            $this->writeValues($id, $v, $values, isset($this->changedReferences[$id]));
            return;
        }
        $this->writeValues($id, $v, [1 => $this->formula('='.$sumActive('T')),
            2 => $this->formula('='.$sumActive('O')),
            3 => $this->formula('=IF('.$ready.','.$sumActive('P').',"")'),
            4 => $this->formula('='.$sumActive('I')),
            6 => $this->formula('=IF('.$ready.','.$sumActive('Q').'-SUM(F'.$v.',J'.$v.',K'.$v.'),"")'),
            7 => $this->formula('=SUMIFS(O'.$lo.':O'.$hi.','.$statusRange.',"ჩაბარებულია")'),
            8 => $this->formula($cash),
            $commissionColumn => $commission], isset($this->changedReferences[$id]));
    }

    private function refreshLegacy(int $id): void
    {
        // The 30 November report has an old vertical footer. Preserve its expense cells
        // and external summary formulas; only extend the explicit order count and cash ranges.
        $group = $this->group($id, '2026-11-30');
        $hi = $group['subtotal'] - 1;
        $cashRow = null;
        foreach ($this->sheets[$id]['rows'] as $r => $row) {
            if ($r >= $group['subtotal'] && ($row[0]['stringValue'] ?? '') === 'ნაღდი — ადგილზე გადახდა') {
                $cashRow = $r;
            }
        }
        if ($cashRow === null) {
            throw new RuntimeException('Legacy cash footer missing; no structural changes planned.');
        }
        $count = fn (string $status): string => 'SUMIFS(T7:T'.$hi.',K7:K'.$hi.',"'.$status.'")';
        $this->writeValues($id, 3, [0 => $this->formula('="სულ: "&SUM(T7:T'.$hi.')&" შეკვეთა  •  ჩასათვლელი: "&('.$count('ჩასაბარებელი').'+'.$count('აღებულია').'+'.$count('ჩაბარებულია').')&"  •  შეჩერებული: "&'.$count('შეჩერებულია').'&"  •  გაუქმებული: "&'.$count('გაუქმებულია'))]);
        $this->writeValues($id, $cashRow, [3 => $this->formula($this->cashDueFormula(7, $hi))]);
    }

    private function refreshMonth(int $id): void
    {
        $days = array_values($this->monthGroups($id));
        $sum = fn (string $old, ?string $aligned = null): string => $days === [] ? '0' : 'SUM('.implode(',', array_map(fn ($group) => ($aligned !== null && $this->alignedFooter($id, $group['subtotal']) ? $aligned : $old).$group['value'], $days)).')';
        $commission = $sum('M');
        $expense = $sum('D', 'P').'+'.$sum('E', 'I').'+'.$sum('F').'+'.$sum('J').'+'.$sum('K').'+'.$commission.'+SUM(SUMIFS(Y:Y,K:K,"ჩასაბარებელი"),SUMIFS(Y:Y,K:K,"აღებულია"),SUMIFS(Y:Y,K:K,"ჩაბარებულია"))';
        $formula = '="შეკვეთები: "&SUM(T:T)&" / ჩასათვლელი: "&'.$sum('B').'&"  •  რეალიზაცია: "&TEXT('.$sum('C', 'O').',"#,##0.00")&" ₾  •  ხარჯები: "&IF(COUNTIF(U:U,"შესავსებია")=0,TEXT('.$expense.',"#,##0.00")&" ₾","შესავსებია")&"  •  მოგება: "&IF(COUNTIF(U:U,"შესავსებია")=0,TEXT('.$sum('G', 'Q').',"#,##0.00")&" ₾","შესავსებია")&"  •  '.self::AGENT_COMMISSION.': "&TEXT('.$commission.',"#,##0.00")&" ₾"';
        $this->writeValues($id, 4, [0 => $this->formula($formula)], isset($this->changedReferences[$id]));
    }

    private function legacyFooterRow(int $id): int
    {
        foreach ($this->sheets[$id]['rows'] as $row => $cells) {
            if (($cells[0]['stringValue'] ?? null) === 'ნაღდი — ადგილზე გადახდა') {
                return (int) $row;
            }
        }

        return 0;
    }

    private function monthKey(int $id): string
    {
        [$month, $year] = explode(' ', $this->title($id), 2);
        return sprintf('%s-%02d', $year, array_search($month, self::MONTHS, true));
    }

    private function refreshMonthlyFooter(int $id, string $month, ?array $payrollByMonth): void
    {
        $header = null;
        foreach ($this->sheets[$id]['rows'] as $row => $cells) {
            if (($cells[0]['stringValue'] ?? '') === self::MONTH_TOTAL) {
                if ($header !== null) {
                    throw new RuntimeException('Duplicate month-end total block.');
                }
                $header = $row;
            }
        }
        if ($header === null && $payrollByMonth === null) {
            return; // Existing callers may reconcile positions without the monthly report.
        }
        $legacyLabels = [];
        $days = $this->isLegacy($id) ? [$this->group($id, '2026-11-30')] : array_values($this->monthGroups($id));
        $dayEnd = $days === [] ? 6 : ($days[count($days) - 1]['value']);
        if ($this->isLegacy($id)) {
            $dayEnd = $days[0]['subtotal'];
            foreach ($this->sheets[$id]['rows'] as $row => $cells) {
                $label = $cells[0]['stringValue'] ?? null;
                if ($row > $days[0]['subtotal'] && ($header === null || $row < $header) && $label !== null) {
                    $legacyLabels[$label] = 'D'.$row;
                    if ($label === 'ნაღდი — ადგილზე გადახდა') {
                        $dayEnd = $row;
                    }
                }
            }
        }

        $payroll = $payrollByMonth[$month] ?? ($header === null ? [] : null);
        if ($payroll !== null && ! is_array($payroll)) {
            throw new RuntimeException('Invalid monthly payroll rows.');
        }
        $labels = [0 => self::MONTH_TOTAL, 1 => 'შეკვეთები', 2 => 'ნაღდი / ადგილზე', 3 => 'ჩაბარებული რეალიზაცია',
            4 => 'რაოდენობა', 5 => 'სხვა ხარჯი', 6 => 'შესყიდვის ჯამი', 7 => 'გაყიდვის ჯამი', 8 => 'კურიერი',
            9 => 'საწვავი / მძღოლი', 10 => 'რეკლამა / ბუსტი', self::OPERATOR_COLUMN => self::AGENT_COMMISSION,
            14 => 'რეალიზაცია', 25 => 'სრული ხარჯი', 26 => 'მოგება (მიმდინარე)'];
        if ($header === null) {
            $header = $dayEnd + 2;
            $oldTotal = $header + 5 + count($payroll ?? []);
            $this->insertRows($id, $dayEnd + 1, $oldTotal - $dayEnd);
            $this->requests[] = ['setDataValidation' => ['range' => $this->grid($id, $header, $oldTotal, 0, self::COLS)]];
            $this->styleSpacerRow($id, $dayEnd + 1);
            $this->styleSpacerRow($id, $header + 2);
            $this->styleMonthlyFooter($id, $header);
            $newBlock = true;
        } else {
            if ($header <= $dayEnd || $this->value($id, $header, 1) !== $labels[1]
                || $this->value($id, $header + 3, 3) !== self::MONTH_PAYROLL) {
                throw new RuntimeException('Existing month-end footer changed unexpectedly.');
            }
            $oldTotal = $header + 5;
            while (is_string($this->value($id, $oldTotal, 3)) && ! $this->isPayrollTotal($id, $oldTotal)) {
                $oldTotal++;
            }
            if (! $this->isPayrollTotal($id, $oldTotal)) {
                throw new RuntimeException('Existing monthly payroll total is missing.');
            }
            $newBlock = false;
        }

        $this->writeValues($id, $header, array_map(fn (string $label): array => $this->text($label), $labels));
        $this->writeValues($id, $header + 1, $this->monthlyFooterValues($id, $month, $days, $legacyLabels, $header + 1),
            isset($this->changedReferences[$id]));
        if ($payroll !== null) {
            $this->writeMonthlyPayroll($id, $header, $oldTotal, $payroll, $newBlock);
        }
    }

    private function monthlyFooterValues(int $id, string $month, array $days, array $legacyLabels, int $valueRow): array
    {
        $columns = [1 => 'B', 2 => 'C', 3 => 'D', 4 => 'E', 5 => 'F', 6 => 'G', 7 => 'H', 8 => 'I', 9 => 'J',
            10 => 'K', self::OPERATOR_COLUMN => 'M', 14 => 'O', 25 => 'Z', 26 => 'AA'];
        $terms = array_fill_keys(array_keys($columns), []);
        foreach ($days as $group) {
            if (! $this->isLegacy($id) && $this->alignedFooter($id, $group['subtotal'])) {
                $daily = array_map(static fn (string $column): string => $column.$group['value'], $columns);
            } else {
                $daily = $this->olderDailyTotals($group, $legacyLabels, $this->isLegacy($id));
            }
            foreach ($daily as $column => $term) {
                $terms[$column][] = $term;
            }
        }
        $values = [0 => $this->number($this->serial($month.'-01'))];
        foreach ($terms as $column => $entries) {
            if ($column === 26 && count($entries) !== count($days)) {
                $values[$column] = $this->formula('=O'.$valueRow.'-Z'.$valueRow);
            } else {
                $values[$column] = $this->formula($entries === [] ? '=0' : '=SUM('.implode(',', $entries).')');
            }
        }
        return $values;
    }

    private function olderDailyTotals(array $group, array $legacyLabels, bool $legacy): array
    {
        $lo = $group['start'];
        $hi = $group['subtotal'] - 1;
        $v = $group['value'];
        $status = 'K'.$lo.':K'.$hi;
        $sum = static fn (string $column): string => 'SUM('.implode(',', array_map(static fn (string $state): string =>
            'SUMIF('.$status.',"'.$state.'",'.$column.$lo.':'.$column.$hi.')', self::ACTIVE)).')';
        $unitSales = 'H'.$lo.':H'.$hi;
        $quantity = 'E'.$lo.':E'.$hi;
        $sales = 'SUMPRODUCT(IFERROR('.$unitSales.',0),'.implode('+', array_map(static fn (string $state): string =>
            '('.$status.'="'.$state.'")', self::ACTIVE)).')';

        if ($legacy) {
            $daily = [1 => $sum('T'), 2 => $legacyLabels['ნაღდი — ადგილზე გადახდა'] ?? '0',
                3 => $legacyLabels['ჩაბარებული რეალიზაცია'] ?? 'SUMIF('.$status.',"ჩაბარებულია",O'.$lo.':O'.$hi.')',
                4 => $sum('E'), 5 => $legacyLabels['სხვა დამატებითი ხარჯი'] ?? '0', 6 => $legacyLabels['ასაღები ფასები'] ?? $sum('P'),
                7 => $sales, 8 => $legacyLabels['კურიერის ხარჯი (I სვეტის ჯამი)'] ?? $sum('I'),
                9 => $legacyLabels['საწვავი / მძღოლი'] ?? '0', 10 => $legacyLabels['რეკლამა / ბუსტი'] ?? '0',
                self::OPERATOR_COLUMN => substr($this->dailyCommissionFormula($lo, $hi), 1), 14 => $legacyLabels['მოსალოდნელი რეალიზაცია'] ?? $sum('O')];
        } else {
            $daily = [1 => 'B'.$v, 2 => 'I'.$v, 3 => 'H'.$v, 4 => $sum('E'), 5 => 'F'.$v, 6 => $sum('P'),
                7 => $sales, 8 => 'E'.$v, 9 => 'J'.$v, 10 => 'K'.$v, self::OPERATOR_COLUMN => 'M'.$v, 14 => 'C'.$v];
        }
        $daily[25] = 'SUM('.implode(',', array_intersect_key($daily, array_fill_keys([5, 6, 8, 9, 10, self::OPERATOR_COLUMN], true))).','.$sum('Y').')';
        return $daily;
    }

    private function styleMonthlyFooter(int $id, int $header): void
    {
        $band = array_replace($this->bandStyle(), ['backgroundColor' => $this->color(25, 77, 84)]);
        $band['textFormat']['fontSize'] = 12;
        $valueStyle = ['backgroundColor' => $this->color(220, 239, 240), 'textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 13, 'bold' => true,
            'foregroundColor' => $this->color(37, 51, 66)], 'horizontalAlignment' => 'RIGHT', 'verticalAlignment' => 'MIDDLE'];
        $this->formatRange($id, $header, $header, 0, self::DISPLAY_COLS, $band + ['wrapStrategy' => 'WRAP', 'horizontalAlignment' => 'CENTER', 'verticalAlignment' => 'MIDDLE']);
        $this->formatRange($id, $header + 1, $header + 1, 0, self::DISPLAY_COLS, $valueStyle);
        $this->rowHeight($id, $header, 51);
        $this->rowHeight($id, $header + 1, 54);
        foreach ([[2, 4], [5, 11], [self::OPERATOR_COLUMN, self::OPERATOR_COLUMN + 1], [14, 15], [25, 27]] as [$from, $end]) {
            $this->formatRange($id, $header + 1, $header + 1, $from, $end, ['numberFormat' => $this->moneyFormat()]);
        }
        $this->formatRange($id, $header + 1, $header + 1, 0, 1, ['numberFormat' => ['type' => 'DATE', 'pattern' => 'mm.yyyy'], 'horizontalAlignment' => 'CENTER']);
        $this->formatRange($id, $header + 1, $header + 1, 26, 27, ['backgroundColor' => $this->color(205, 236, 213)]);
    }

    private function isPayrollTotal(int $id, int $row): bool
    {
        return $this->value($id, $row, 3) === self::PAYROLL_TOTAL && isset($this->cell($id, $row, 4)['formulaValue']);
    }

    private function writeMonthlyPayroll(int $id, int $header, int $oldTotal, array $payroll, bool $newBlock): void
    {
        $first = $header + 5;
        $total = $first + count($payroll);
        if ($total > $oldTotal) {
            $this->insertRows($id, $oldTotal, $total - $oldTotal);
        }
        $this->writeValues($id, $header + 3, [3 => $this->text(self::MONTH_PAYROLL)]);
        $this->writeValues($id, $header + 4, [3 => $this->text(self::OPERATOR_HEADER), 4 => $this->text('შეკვეთები'),
            5 => $this->text('გაყიდვები საკომისიოსთვის'), 6 => $this->text('საკომისიო 2%')]);
        foreach (array_values($payroll) as $offset => $entry) {
            if (! is_string($entry['operator_name'] ?? null) || trim($entry['operator_name']) === ''
                || ! is_int($entry['orders'] ?? null) || $entry['orders'] < 0 || ! is_int($entry['base_cents'] ?? null)
                || $entry['base_cents'] < 0 || ! is_int($entry['commission_cents'] ?? null) || $entry['commission_cents'] < 0) {
                throw new RuntimeException('Invalid monthly payroll entry.');
            }
            $this->writeValues($id, $first + $offset, [3 => $this->text($entry['operator_name']), 4 => $this->number($entry['orders']),
                5 => $this->number($entry['base_cents'] / 100), 6 => $this->number($entry['commission_cents'] / 100)]);
        }
        $sum = fn (string $col): array => $this->formula($first === $total ? '=0' : '=SUM('.$col.$first.':'.$col.($total - 1).')');
        $this->writeValues($id, $total, [3 => $this->text(self::PAYROLL_TOTAL), 4 => $sum('E'), 5 => $sum('F'), 6 => $sum('G')],
            isset($this->changedReferences[$id]));
        if ($total < $oldTotal) {
            for ($row = $total + 1; $row <= $oldTotal; $row++) {
                $this->writeValues($id, $row, array_fill(3, 4, null));
            }
            $this->formatRange($id, $total + 1, $oldTotal, 3, 7, ['backgroundColor' => $this->color(255, 255, 255)]);
        }
        if ($newBlock || $total !== $oldTotal) {
            $band = $this->bandStyle() + ['verticalAlignment' => 'MIDDLE', 'wrapStrategy' => 'WRAP'];
            $this->formatRange($id, $header + 3, $header + 4, 3, 7, $band);
            $this->rowHeight($id, $header + 3, 35);
            $this->rowHeight($id, $header + 4, 37);
            if ($total > $first) {
                $this->formatRange($id, $first, $total - 1, 3, 7, ['backgroundColor' => $this->color(247, 250, 252),
                    'textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 11, 'bold' => false, 'foregroundColor' => $this->color(37, 51, 66)],
                    'verticalAlignment' => 'MIDDLE', 'wrapStrategy' => 'WRAP']);
                $this->formatRange($id, $first, $total - 1, 5, 7, ['numberFormat' => $this->moneyFormat()]);
            }
            $this->formatRange($id, $total, $total, 3, 7, ['backgroundColor' => $this->color(220, 239, 240),
                'textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 12, 'bold' => true, 'foregroundColor' => $this->color(37, 51, 66)], 'verticalAlignment' => 'MIDDLE']);
            $this->formatRange($id, $total, $total, 5, 7, ['numberFormat' => $this->moneyFormat()]);
            $this->rowHeight($id, $total, 35);
        }
    }

    private function alignedFooterBorders(int $id, int $header, int $value): void
    {
        $border = ['style' => 'SOLID', 'color' => $this->color(126, 164, 168)];
        $this->requests[] = ['updateBorders' => ['range' => $this->grid($id, $header, $value, 0, 18), 'top' => $border, 'bottom' => $border, 'left' => $border, 'right' => $border, 'innerHorizontal' => $border, 'innerVertical' => $border]];
    }

    /** Upgrade just the extra total columns when an existing aligned footer predates R. */
    private function styleAlignedFooterExtension(int $id, int $header, int $value): void
    {
        $band = $this->bandStyle();
        $band['textFormat']['fontSize'] = 12;
        $band['backgroundColor'] = $this->color(36, 91, 99);
        $this->formatRange($id, $header, $header, 16, 18, $band + ['wrapStrategy' => 'WRAP', 'horizontalAlignment' => 'CENTER', 'verticalAlignment' => 'MIDDLE']);
        $this->formatRange($id, $value, $value, 17, 18, ['backgroundColor' => $this->color(220, 239, 240), 'textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 13, 'bold' => true, 'foregroundColor' => $this->color(37, 51, 66)], 'horizontalAlignment' => 'RIGHT', 'verticalAlignment' => 'MIDDLE', 'numberFormat' => $this->moneyFormat()]);
        $this->alignedFooterBorders($id, $header, $value);
    }

    private function styleVisibleCostFooter(int $id, int $header, int $value): void
    {
        $band = $this->bandStyle();
        $band['textFormat']['fontSize'] = 12;
        $band['backgroundColor'] = $this->color(36, 91, 99);
        $this->formatRange($id, $header, $header, 25, 27, $band + ['wrapStrategy' => 'WRAP', 'horizontalAlignment' => 'CENTER', 'verticalAlignment' => 'MIDDLE']);
        $this->formatRange($id, $value, $value, 25, 27, ['backgroundColor' => $this->color(220, 239, 240), 'textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 13, 'bold' => true, 'foregroundColor' => $this->color(37, 51, 66)], 'horizontalAlignment' => 'RIGHT', 'verticalAlignment' => 'MIDDLE', 'numberFormat' => $this->moneyFormat()]);
        $this->formatRange($id, $value, $value, 26, 27, ['backgroundColor' => $this->color(205, 236, 213)]);
        $border = ['style' => 'SOLID', 'color' => $this->color(126, 164, 168)];
        $this->requests[] = ['updateBorders' => ['range' => $this->grid($id, $header, $value, 25, 27), 'top' => $border, 'bottom' => $border, 'left' => $border, 'right' => $border, 'innerHorizontal' => $border, 'innerVertical' => $border]];
    }

    private function styleDailyCommission(int $id, int $header, int $value): void
    {
        $column = self::OPERATOR_COLUMN;
        $band = $this->bandStyle();
        $band['backgroundColor'] = $this->color(36, 91, 99);
        $band['textFormat']['fontSize'] = 12;
        $this->formatRange($id, $header, $header, $column, $column + 1, $band + ['wrapStrategy' => 'WRAP', 'horizontalAlignment' => 'CENTER', 'verticalAlignment' => 'MIDDLE']);
        $this->formatRange($id, $value, $value, $column, $column + 1, ['backgroundColor' => $this->color(220, 239, 240), 'textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 13, 'bold' => true, 'foregroundColor' => $this->color(37, 51, 66)], 'horizontalAlignment' => 'RIGHT', 'verticalAlignment' => 'MIDDLE', 'numberFormat' => $this->moneyFormat()]);
        $border = ['style' => 'SOLID', 'color' => $this->color(126, 164, 168)];
        $this->requests[] = ['updateBorders' => ['range' => $this->grid($id, $header, $value, $column, $column + 1), 'top' => $border, 'bottom' => $border, 'left' => $border, 'right' => $border, 'innerHorizontal' => $border]];
    }

    /** Insert exactly one date section for the source's first order position on that date. */
    private function createDay(int $id, string $date): void
    {
        $groups = $this->monthGroups($id);
        if (isset($groups[$date])) {
            throw new RuntimeException('Cannot create a duplicate day section.');
        }
        $r = 7;
        foreach ($groups as $day => $group) {
            if ($day > $date) {
                $r = $group['header'];
                break;
            }
            $r = $group['value'] + 1;
        }
        // Insert rather than overwriting a spacer/blank row where an employee might be editing.
        $this->insertRows($id, $r, 4);
        $this->requests[] = ['setDataValidation' => ['range' => $this->grid($id, $r, $r + 3, 0, self::COLS)]];
        $serial = $this->serial($date);
        $this->writeValues($id, $r, [0 => $this->number($serial), 1 => $this->text(self::DAY_HEADER)]);
        $dayBand = $this->bandStyle();
        $dayBand['textFormat']['fontSize'] = 12;
        $this->formatRange($id, $r, $r, 0, self::DISPLAY_COLS, $dayBand);
        $this->rowHeight($id, $r, 48);
        $this->formatRange($id, $r, $r, 0, 1, ['numberFormat' => ['type' => 'DATE', 'pattern' => 'dd.mm.yyyy']]);
        $this->styleOrder($id, $r + 1);
        $labels = [0 => self::DAY_TOTAL, 1 => 'შეკვეთები', 2 => 'ნაღდი / ადგილზე', 3 => 'ჩაბარებული რეალიზაცია', 4 => 'რაოდენობა', 5 => 'სხვა ხარჯი', 6 => 'შესყიდვის ჯამი', 7 => 'გაყიდვის ჯამი', 8 => 'კურიერი', 9 => 'საწვავი / მძღოლი', 10 => 'რეკლამა / ბუსტი', 14 => 'რეალიზაცია', 15 => 'შესყიდვის ხარჯი', 16 => 'მოგება (მიმდინარე)', 17 => 'სრული ხარჯი', 25 => 'სრული ხარჯი', 26 => 'მოგება (მიმდინარე)'];
        $this->writeValues($id, $r + 2, array_map(fn ($v) => $this->text($v), $labels));
        $footerBand = array_replace($dayBand, ['backgroundColor' => $this->color(36, 91, 99)]);
        $this->formatRange($id, $r + 2, $r + 2, 0, 18, $footerBand + ['wrapStrategy' => 'WRAP', 'horizontalAlignment' => 'CENTER', 'verticalAlignment' => 'MIDDLE']);
        $this->rowHeight($id, $r + 2, 56);
        $this->writeValues($id, $r + 3, [0 => $this->number($serial)]);
        $this->rowHeight($id, $r + 3, 64);
        $this->formatRange($id, $r + 3, $r + 3, 0, 18, ['backgroundColor' => $this->color(220, 239, 240), 'textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 13, 'bold' => true, 'foregroundColor' => $this->color(37, 51, 66)], 'horizontalAlignment' => 'RIGHT', 'verticalAlignment' => 'MIDDLE']);
        $this->formatRange($id, $r + 3, $r + 3, 0, 1, ['numberFormat' => ['type' => 'DATE', 'pattern' => 'dd.mm.yyyy']]);
        foreach ([1, 4] as $c) {
            $this->formatRange($id, $r + 3, $r + 3, $c, $c + 1, ['numberFormat' => ['type' => 'NUMBER', 'pattern' => '0']]);
        }
        foreach ([0, 1, 4] as $c) {
            $this->formatRange($id, $r + 3, $r + 3, $c, $c + 1, ['horizontalAlignment' => 'CENTER']);
        }
        foreach ([[2, 4], [5, 11], [14, 18]] as [$lo, $hi]) {
            $this->formatRange($id, $r + 3, $r + 3, $lo, $hi, ['numberFormat' => $this->moneyFormat()]);
        }
        foreach ([5, 9, 10] as $c) {
            $manual = $this->manualStyle();
            $manual['textFormat']['fontSize'] = 13;
            $this->formatRange($id, $r + 3, $r + 3, $c, $c + 1, $manual);
            $this->setNonnegativeValidation($id, $r + 3, $c);
        }
        $this->formatRange($id, $r + 3, $r + 3, 16, 17, ['backgroundColor' => $this->color(205, 236, 213)]);
        $this->alignedFooterBorders($id, $r + 2, $r + 3);
        $this->styleVisibleCostFooter($id, $r + 2, $r + 3);
    }

    private function newMonth(string $date, string $title): int
    {
        $id = (int) sprintf('%u', crc32('iapi-accounting:'.$title)) % 1999999999 + 1;
        while (isset($this->sheets[$id])) {
            $id = $id % 1999999999 + 1;
        }
        $this->sheets[$id] = ['properties' => ['sheetId' => $id, 'title' => $title, 'gridProperties' => ['rowCount' => 1000, 'columnCount' => self::COLS]], 'rows' => []];
        $this->requests[] = ['addSheet' => ['properties' => ['sheetId' => $id, 'title' => $title,
            'gridProperties' => ['rowCount' => 1000, 'columnCount' => self::COLS, 'frozenRowCount' => 6, 'hideGridlines' => true],
            'tabColorStyle' => ['rgbColor' => $this->color(242, 102, 35)]]]];
        $this->stats['created_months']++;
        $this->formatRange($id, 1, 1000, 0, self::DISPLAY_COLS, ['textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 10], 'verticalAlignment' => 'MIDDLE']);
        foreach ([2, 3, 4, 5] as $r) {
            $this->requests[] = ['mergeCells' => ['range' => $this->grid($id, $r, $r, 0, self::DISPLAY_COLS), 'mergeType' => 'MERGE_ALL']];
        }
        foreach ([2 => 32, 3 => 25, 4 => 32, 5 => 25, 6 => 46] as $row => $height) {
            $this->rowHeight($id, $row, $height);
        }
        $this->writeValues($id, 2, [0 => $this->text('IAPI · '.$title)]);
        $this->writeValues($id, 3, [0 => $this->text('მიწოდების შეკვეთები — უშუალოდ IAPI-დან; ყვითელი უჯრები შეავსეთ ხელით.')]);
        $this->writeValues($id, 5, [0 => $this->text($this->lineTotalInstructions())]);
        $this->formatRange($id, 2, 2, 0, self::DISPLAY_COLS, ['textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 16, 'bold' => true, 'foregroundColor' => $this->color(37, 51, 66)]]);
        $this->formatRange($id, 4, 4, 0, self::DISPLAY_COLS, $this->bandStyle());
        $headers = ['თარიღი', 'კლიენტი', 'ტელეფონი', 'ნივთი', 'რაოდ.', 'გადახდის მეთოდი', 'შესყიდვის ჯამი', 'გაყიდვის ჯამი', 'კურიერის ხარჯი', 'მისამართი', 'სტატუსი', 'მომწოდებელი', self::OPERATOR_HEADER, 'მიწოდება კლიენტისგან (ერთხელ)', 'რეალიზაცია', 'აღების ხარჯი', 'მოგება (დღის ხარჯებამდე)', 'შეკვეთის ნომერი', 'პოზიციის ID', 'პირველი პოზიცია (1/0)', 'შევსება', 'საიტის ფასი ერთეული', 'ონლაინ განვადების დამატება', 'გადახდის კოდი', 'შეკვეთის სხვა ხარჯი (ერთხელ)', 'სრული ხარჯი', 'მოგება (დღის ხარჯებამდე)', 'მომწოდებელი', 'შეკვეთის ნომერი', self::CASH_HEADER];
        $this->writeValues($id, 6, array_map(fn ($v) => $this->text($v), $headers));
        $this->formatRange($id, 6, 6, 0, self::DISPLAY_COLS, $this->bandStyle() + ['wrapStrategy' => 'WRAP']);
        foreach ([108, 160, 135, 330, 76, 160, 115, 115, 100, 240, 160, 125, 145, 100, 130, 135, 130, 145, 150, 100, 100, 115, 100, 110, 120, 135, 135, 145, 165] as $col => $width) {
            $this->requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => $col, 'endIndex' => $col + 1], 'properties' => ['pixelSize' => $width], 'fields' => 'pixelSize']];
        }
        foreach ($this->hiddenDeliveryColumns($id) as [$a, $b]) {
            $this->requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => $a, 'endIndex' => $b], 'properties' => ['hiddenByUser' => true], 'fields' => 'hiddenByUser']];
        }
        $this->appendStatusRules($id, 1000, 0, self::DISPLAY_COLS);
        return $id;
    }

    private function appendStatusRules(int $id, int $lastRow, int $from, int $to): void
    {
        foreach (['გაუქმებულია' => [255, 145, 145], 'შეჩერებულია' => [228, 208, 250], 'ამოღებულია' => [224, 224, 224], 'არააქტიურია' => [224, 224, 224], 'ჩაბარებულია' => [220, 245, 221]] as $status => $rgb) {
            $this->requests[] = ['addConditionalFormatRule' => ['index' => 0, 'rule' => ['ranges' => [$this->grid($id, 7, $lastRow, $from, $to)],
                'booleanRule' => ['condition' => ['type' => 'CUSTOM_FORMULA', 'values' => [['userEnteredValue' => '=$K7="'.$status.'"']]], 'format' => ['backgroundColor' => $this->color(...$rgb)]]]]];
        }
    }

    private function styleOrder(int $id, int $r): void
    {
        $this->formatRange($id, $r, $r, 0, self::DISPLAY_COLS, ['backgroundColor' => $this->color(255, 255, 255), 'verticalAlignment' => 'MIDDLE', 'wrapStrategy' => 'WRAP', 'textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 10, 'foregroundColor' => $this->color(26, 39, 52)]]);
        $this->rowHeight($id, $r, 40);
        $this->formatRange($id, $r, $r, 0, 1, ['numberFormat' => ['type' => 'DATE', 'pattern' => 'dd.mm.yyyy']]);
        foreach ([6, 8, 13, 14, 15, 16, 21, 24, 25, 26] as $col) {
            $this->formatRange($id, $r, $r, $col, $col + 1, ['numberFormat' => $this->moneyFormat()]);
        }
        foreach ([6, 8, 24] as $col) {
            $this->formatRange($id, $r, $r, $col, $col + 1, $this->manualStyle());
            $this->setNonnegativeValidation($id, $r, $col);
        }
        foreach ([7, 14, 15, 16, 20, 22] as $col) {
            $this->formatRange($id, $r, $r, $col, $col + 1, ['backgroundColor' => $this->color(230, 240, 255)]);
        }
        $this->formatRange($id, $r, $r, 7, 8, ['numberFormat' => $this->moneyFormat()]);
        $this->formatRange($id, $r, $r, 22, 23, ['numberFormat' => ['type' => 'PERCENT', 'pattern' => '0%']]);
        $this->setOrderValidation($id, $r);
    }

    private function setOrderValidation(int $id, int $r): void
    {
        $this->requests[] = ['setDataValidation' => ['range' => $this->grid($id, $r, $r, 10, 11), 'rule' => ['condition' => ['type' => 'ONE_OF_LIST', 'values' => array_map(fn ($value) => ['userEnteredValue' => $value], array_merge(array_values(self::STATUS), ['დაბრუნებულია', 'არააქტიურია']))], 'showCustomUi' => true, 'strict' => true]]];
    }

    private function rowHeight(int $id, int $r, int $height): void
    {
        $this->requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'ROWS', 'startIndex' => $r - 1, 'endIndex' => $r], 'properties' => ['pixelSize' => $height], 'fields' => 'pixelSize']];
    }

    /** Normalize manual money only. Sparse value writes leave notes and formatting intact. */
    private function normalizeManualCurrencyText(array $positions): void
    {
        foreach ($positions as $ref) {
            $id = (int) $ref['sheet'];
            $row = (int) $ref['row'];
            $columns = [6];
            if ((float) ($this->cell($id, $row, 19)['numberValue'] ?? 0) === 1.0) {
                $columns = [6, 8, 24];
            }
            $this->normalizeMoneyCells($id, $row, $columns);
        }
        foreach ($this->sheets as $id => $sheet) {
            if (! self::isManagedTitle($sheet['properties']['title'])) {
                continue;
            }
            if ($this->isLegacy((int) $id)) {
                $footer = $this->group((int) $id, '2026-11-30')['subtotal'];
                foreach ($sheet['rows'] as $row => $cells) {
                    if ($row > $footer && in_array($cells[0]['stringValue'] ?? null, ['სხვა დამატებითი ხარჯი', 'საწვავი / მძღოლი', 'რეკლამა / ბუსტი'], true)
                        && ! isset($cells[18])) {
                        $this->normalizeMoneyCells((int) $id, (int) $row, [3]);
                    }
                }
            } else {
                foreach ($this->monthGroups((int) $id) as $group) {
                    // The day courier total is generated; it is never a manual override.
                    $this->normalizeMoneyCells((int) $id, $group['value'], [5, 9, 10]);
                }
            }
        }
        $id = self::DECEMBER_SUMMARY;
        if (isset($this->sheets[$id]) && $this->title($id) === 'დღიური ჯამები'
            && $this->value($id, 2, 0) === 'დღიური ჯამები · დეკემბერი 2026'
            && $this->value($id, 5, 0) === 'თარიღი' && $this->value($id, 5, 12) === 'შესავსები პოზიცია') {
            foreach ($this->decemberSummaryDateRows($id) as $row) {
                $this->normalizeMoneyCells($id, $row, [7, 8, 9]);
            }
        }
    }

    private function normalizeMoneyCells(int $id, int $row, array $columns): void
    {
        foreach ($columns as $column) {
            $cell = $this->cell($id, $row, $column);
            if (isset($cell['formulaValue']) || ! isset($cell['stringValue'])) {
                continue;
            }
            $amount = CurrencyTextMoney::parse($cell['stringValue']);
            if ($amount !== null && $this->writeValues($id, $row, [$column => $this->number($amount)])) {
                $this->stats['normalized_currency_cells']++;
            }
        }
    }

    private function setNonnegativeValidation(int $id, int $r, int $c): void
    {
        $column = $c === 8 ? 'I' : 'Y';
        $condition = in_array($c, [8, 24], true)
            ? ['type' => 'CUSTOM_FORMULA', 'values' => [['userEnteredValue' => '=OR($S'.$r.'="",ISBLANK('.$column.$r.'),AND($T'.$r.'=1,ISNUMBER('.$column.$r.'),'.$column.$r.'>=0))']]]
            : ['type' => 'NUMBER_GREATER_THAN_EQ', 'values' => [['userEnteredValue' => '0']]];
        $this->requests[] = ['setDataValidation' => ['range' => $this->grid($id, $r, $r, $c, $c + 1), 'rule' => ['condition' => $condition, 'strict' => true, 'showCustomUi' => true]]];
    }

    /** Sparse, field-restricted updates; adjacent changed cells coalesce. */
    private function writeValues(int $id, int $row, array $cells, bool $rewriteFormulas = false): bool
    {
        $changed = [];
        foreach ($cells as $col => $value) {
            $actual = $this->cell($id, $row, (int) $col);
            // Sheets can adjust references during earlier moves, inserts, and deletes in this batch.
            if ($this->sameCell($actual, $value) && ! ($rewriteFormulas && isset($value['formulaValue']))) {
                continue;
            }
            $changed[(int) $col] = $value;
            if ($value === null) {
                unset($this->sheets[$id]['rows'][$row][$col]);
            } else {
                $this->sheets[$id]['rows'][$row][$col] = $value;
            }
        }
        if ($changed === []) {
            return false;
        }
        ksort($changed);
        $start = null;
        $last = null;
        $run = [];
        foreach ($changed as $col => $value) {
            if ($start !== null && $col !== $last + 1) {
                $this->writeRun($id, $row, $start, $run);
                $start = null;
                $run = [];
            }
            $start ??= $col;
            $last = $col;
            $run[] = $value === null ? new \stdClass() : ['userEnteredValue' => $value];
        }
        $this->writeRun($id, $row, $start, $run);
        return true;
    }

    private function writeRun(int $id, int $row, int $start, array $cells): void
    {
        $this->requests[] = ['updateCells' => ['range' => $this->grid($id, $row, $row, $start, $start + count($cells)), 'rows' => [['values' => $cells]], 'fields' => 'userEnteredValue']];
    }

    private function cell(int $id, int $r, int $c): ?array
    {
        return $this->sheets[$id]['rows'][$r][$c] ?? null;
    }

    private function value(int $id, int $r, int $c): mixed
    {
        $cell = $this->cell($id, $r, $c);
        return $cell === null ? null : reset($cell);
    }

    private function sameCell(?array $a, ?array $b): bool
    {
        if (($a === null || ($a['stringValue'] ?? null) === '') && ($b === null || ($b['stringValue'] ?? null) === '')) {
            return true;
        }
        if (isset($a['numberValue'], $b['numberValue'])) {
            return (float) $a['numberValue'] === (float) $b['numberValue'];
        }
        return $a === $b;
    }

    private function text(string $value): array { return ['stringValue' => $value]; }
    private function number(int|float $value): array { return ['numberValue' => $value]; }
    private function formula(string $value): array { return ['formulaValue' => $value]; }

    private function grid(int $id, int $from, int $to, int $c0, int $c1): array
    {
        return ['sheetId' => $id, 'startRowIndex' => $from - 1, 'endRowIndex' => $to, 'startColumnIndex' => $c0, 'endColumnIndex' => $c1];
    }

    private function formatRange(int $id, int $from, int $to, int $c0, int $c1, array $format): void
    {
        $this->requests[] = ['repeatCell' => ['range' => $this->grid($id, $from, $to, $c0, $c1), 'cell' => ['userEnteredFormat' => $format],
            'fields' => implode(',', array_map(fn ($k) => 'userEnteredFormat.'.$k, array_keys($format)))]];
    }

    private function color(int $r, int $g, int $b): array { return ['red' => $r / 255, 'green' => $g / 255, 'blue' => $b / 255]; }
    private function moneyFormat(): array { return ['type' => 'NUMBER', 'pattern' => '#,##0.00 "₾";[Red]-#,##0.00 "₾";0.00 "₾"']; }
    private function bandStyle(): array { return ['backgroundColor' => $this->color(37, 51, 66), 'textFormat' => ['fontFamily' => 'Arial', 'fontSize' => 10, 'bold' => true, 'foregroundColor' => $this->color(255, 255, 255)]]; }
    private function manualStyle(): array { return ['backgroundColor' => $this->color(255, 240, 210), 'textFormat' => ['foregroundColor' => $this->color(124, 66, 21), 'bold' => true]]; }

    /** December's existing separate report is a live view of canonical daily blocks. */
    private function isDecemberCommissionLink(array $cell): bool
    {
        $formula = $cell['formulaValue'] ?? '';
        return in_array($this->generatedShape($formula), ["='დეკემბერი 2026'!M#", "='დეკემბერი 2026'!AB#"], true);
    }

    private function ensureDecemberCommissionColumn(int $id): void
    {
        $label = $this->value($id, 5, 14);
        if ($label === self::AGENT_COMMISSION) {
            return;
        }
        foreach ($this->sheets[$id]['rows'] as $r => $row) {
            if ($r >= 5 && $this->hasEnteredValue($row[14] ?? null)) {
                throw new RuntimeException('December commission would replace an existing summary column; review its layout.');
            }
        }
        $columns = (int) $this->sheets[$id]['properties']['gridProperties']['columnCount'];
        if ($columns === 14) {
            $this->requests[] = ['appendDimension' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'length' => 1]];
            $this->sheets[$id]['properties']['gridProperties']['columnCount']++;
        }
        $this->writeValues($id, 5, [14 => $this->text(self::AGENT_COMMISSION)]);
        $this->formatRange($id, 5, 5, 14, 15, $this->bandStyle() + ['wrapStrategy' => 'WRAP', 'horizontalAlignment' => 'CENTER', 'verticalAlignment' => 'MIDDLE']);
        $this->formatRange($id, 6, 6, 14, 15, $this->bandStyle() + ['numberFormat' => $this->moneyFormat()]);
        $last = (int) $this->sheets[$id]['properties']['gridProperties']['rowCount'];
        $this->formatRange($id, 8, $last, 14, 15, ['numberFormat' => $this->moneyFormat()]);
        $this->requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => 14, 'endIndex' => 15], 'properties' => ['pixelSize' => 125, 'hiddenByUser' => false], 'fields' => 'pixelSize,hiddenByUser']];
    }

    private function refreshSeparateDecemberSummary(int $monthId): void
    {
        if ($this->title($monthId) !== 'დეკემბერი 2026') {
            return;
        }
        $summaryId = self::DECEMBER_SUMMARY;
        if (! isset($this->sheets[$summaryId])) {
            $this->warnings[] = 'The existing December daily-summary tab was not available; no other worksheet was repurposed.';
            return;
        }
        if ($this->title($summaryId) !== 'დღიური ჯამები' || $this->value($summaryId, 2, 0) !== 'დღიური ჯამები · დეკემბერი 2026'
            || $this->value($summaryId, 5, 0) !== 'თარიღი' || $this->value($summaryId, 5, 12) !== 'შესავსები პოზიცია') {
            throw new RuntimeException('December daily-summary worksheet layout changed; review before syncing.');
        }
        $hasOrderOther = in_array($this->value($summaryId, 5, 13), ['შეკვეთის სხვა ხარჯი', 'ბანკის ხარჯი'], true);
        $this->ensureDecemberCommissionColumn($summaryId);
        $groups = $this->monthGroups($monthId);
        ksort($groups);
        $dateRows = $this->decemberSummaryDateRows($summaryId);
        $removeRows = [];
        foreach (array_keys($this->removedDays[$monthId] ?? []) as $date) {
            if (isset($dateRows[$date])) {
                if ($this->separateSummaryHasManualExpense($date)) {
                    throw new RuntimeException('A removed day has an independent summary expense or note; review before synchronization.');
                }
                $removeRows[] = $dateRows[$date];
            }
        }
        rsort($removeRows, SORT_NUMERIC);
        foreach ($removeRows as $row) {
            $this->deleteRows($summaryId, $row, 1);
        }
        if ($removeRows !== []) {
            $dateRows = $this->decemberSummaryDateRows($summaryId);
        }
        foreach ($groups as $date => $group) {
            if (! isset($dateRows[$date])) {
                // Insert before the nearest later date, or append immediately after the last date.
                // The row is fresh; a blank existing row may be a user's unsaved draft.
                $at = $dateRows === [] ? 8 : max(array_values($dateRows)) + 1;
                foreach ($dateRows as $existing => $r) {
                    if (strcmp($existing, $date) > 0) {
                        $at = $r;
                        break;
                    }
                }
                $this->insertRows($summaryId, $at, 1);
                $this->writeValues($summaryId, $at, [0 => $this->number($this->serial($date))]);
                $this->formatRange($summaryId, $at, $at, 0, 1, ['numberFormat' => ['type' => 'DATE', 'pattern' => 'dd.mm.yyyy']]);
                foreach ([1, 2, 12] as $col) {
                    $this->formatRange($summaryId, $at, $at, $col, $col + 1, ['numberFormat' => ['type' => 'NUMBER', 'pattern' => '0']]);
                }
                $this->formatRange($summaryId, $at, $at, 3, 12, ['numberFormat' => $this->moneyFormat()]);
                if ($hasOrderOther) {
                    $this->formatRange($summaryId, $at, $at, 13, 14, ['numberFormat' => $this->moneyFormat()]);
                }
                $this->formatRange($summaryId, $at, $at, 14, 15, ['numberFormat' => $this->moneyFormat()]);
                $this->formatRange($summaryId, $at, $at, 7, 10, $this->manualStyle());
                $this->formatRange($summaryId, $at, $at, 11, 12, ['backgroundColor' => $this->color(205, 236, 213), 'textFormat' => ['bold' => true, 'foregroundColor' => $this->color(35, 91, 48)]]);
                $this->rowHeight($summaryId, $at, 26);
                $dateRows = $this->decemberSummaryDateRows($summaryId);
            }
        }
        // Compute row references only after every insert in both worksheets has completed.
        $rewriteFormulas = isset($this->changedReferences[$monthId]) || isset($this->changedReferences[$summaryId]);
        $month = "'".str_replace("'", "''", $this->title($monthId))."'!";
        foreach ($groups as $date => $group) {
            $r = $dateRows[$date];
            $lo = (int) $group['start'];
            $hi = (int) $group['subtotal'] - 1;
            $footer = (int) $group['value'];
            $range = static fn (string $col): string => $month.'$'.$col.'$'.$lo.':$'.$col.'$'.$hi;
            $status = static fn (string $col, string $state): string => $hi < $lo ? '0'
                : 'SUMIFS('.$range($col).','.$range('A').',$A'.$r.','.$range('K').',"'.$state.'")';
            $sumActive = static fn (string $col): string => implode('+', array_map(static fn (string $state): string => $status($col, $state), self::ACTIVE));
            $missing = $hi < $lo ? '0' : 'COUNTIFS('.$range('A').',$A'.$r.','.$range('U').',"შესავსებია")';
            $values = [
                1 => $this->formula('='.$sumActive('T')),
                2 => $this->formula('='.$status('T', 'ჩაბარებულია')),
                3 => $this->formula('='.$sumActive('O')),
                4 => $this->formula('='.$status('O', 'ჩაბარებულია')),
                5 => $this->formula('=IF($M'.$r.'>0,"",'.$sumActive('P').')'),
                6 => $this->formula('='.$sumActive('I')),
                10 => $this->formula('=IF($M'.$r.'>0,"",'.$sumActive('Q').')'),
                11 => $this->formula('=IF(ISNUMBER(K'.$r.'),K'.$r.'-SUM(H'.$r.':J'.$r.'),"")'),
                12 => $this->formula('='.$missing),
                14 => $this->formula('='.$month.'M'.$footer),
            ];
            if ($hasOrderOther) {
                $values[13] = $this->formula('=IF($M'.$r.'>0,"",'.$sumActive('Y').')');
            }
            foreach ([7 => [9, 'J'], 8 => [10, 'K'], 9 => [5, 'F']] as $summaryCol => [$canonicalCol, $canonicalLetter]) {
                $current = $this->cell($summaryId, $r, $summaryCol);
                if ($current !== null && ! isset($current['formulaValue']) && ($current['stringValue'] ?? null) !== '') {
                    // Human edit may be awaiting the two-way onEdit transfer. Never overwrite it.
                    if (! $this->sameCell($current, $this->cell($monthId, $footer, $canonicalCol))) {
                        throw new RuntimeException('A daily-summary expense differs from its canonical day input; finish the manual expense transfer before syncing.');
                    }
                    $this->warnings[] = 'An equal manually entered December expense was retained instead of overwriting the literal with a formula.';
                    continue;
                }
                if (isset($current['formulaValue']) && $this->formulaShape(str_replace('$', '', $current['formulaValue'])) !== $this->formulaShape('='.$month.$canonicalLetter.'1')) {
                    $this->warnings[] = 'An independently entered December expense formula was preserved for manual review.';
                    continue;
                }
                $values[$summaryCol] = $this->formula('='.$month.$canonicalLetter.$footer);
            }
            $this->writeValues($summaryId, $r, $values, $rewriteFormulas);
        }
        if (array_diff_key($dateRows, $groups) !== []) {
            $this->warnings[] = 'Existing December summary dates without a current order-day group were kept; no historical/manual summary row was deleted.';
        }
        $monthly = [];
        foreach ([1 => 'B', 2 => 'C', 3 => 'D', 4 => 'E', 6 => 'G', 7 => 'H', 8 => 'I', 9 => 'J', 12 => 'M', 14 => 'O'] as $col => $letter) {
            $monthly[$col] = $this->formula('=SUM('.$letter.'8:'.$letter.')');
        }
        $guarded = [5 => 'F', 10 => 'K', 11 => 'L'];
        if ($hasOrderOther) {
            $guarded[13] = 'N';
        }
        foreach ($guarded as $col => $letter) {
            $monthly[$col] = $this->formula('=IF($M6>0,"",SUM('.$letter.'8:'.$letter.'))');
        }
        $this->writeValues($summaryId, 6, $monthly, $rewriteFormulas);
    }

    /** @return array<string,int> Existing summary dates in chronological order; duplicate or corrupt dates fail closed. */
    private function decemberSummaryDateRows(int $id): array
    {
        $rows = $this->sheets[$id]['rows'];
        ksort($rows);
        $dates = [];
        $previous = null;
        foreach ($rows as $r => $cells) {
            if ($r < 8 || ! isset($cells[0]) || ($cells[0]['stringValue'] ?? null) === '') {
                continue;
            }
            $serial = $cells[0]['numberValue'] ?? null;
            if ((! is_int($serial) && ! is_float($serial)) || floor((float) $serial) !== (float) $serial) {
                throw new RuntimeException('December summary contains an invalid date row.');
            }
            $date = $this->dateFromSerial((int) $serial);
            if (! str_starts_with($date, '2026-12-') || isset($dates[$date]) || ($previous !== null && strcmp($previous, $date) >= 0)) {
                throw new RuntimeException('December summary dates are duplicated, out of order, or outside December.');
            }
            $dates[$date] = (int) $r;
            $previous = $date;
        }
        return $dates;
    }

    /**
     * Order real keyed rows by supplier within each dated section. Unkeyed
     * drafts, unknown rows and day furniture remain fixed barriers. A full row
     * move carries manual cells, notes, formatting and every trailing column.
     */
    private function sortActualOrdersBySupplier(): void
    {
        $this->stats['sorted_rows'] ??= 0;
        foreach ($this->sheets as $id => $sheet) {
            $id = (int) $id;
            if (! self::isManagedTitle($sheet['properties']['title'] ?? '')) {
                continue;
            }
            $groups = $this->isLegacy($id)
                ? ['2026-11-30' => $this->group($id, '2026-11-30')]
                : $this->monthGroups($id);
            foreach ($groups as $date => $group) {
                $end = $group['subtotal'] - 1;
                $row = $group['start'];
                while ($row <= $end) {
                    if ($this->actualSortKey($id, $row, $date) === null) {
                        $row++;
                        continue;
                    }
                    $start = $row;
                    $run = [];
                    while ($row <= $end && ($key = $this->actualSortKey($id, $row, $date)) !== null) {
                        $supplier = trim((string) ($this->cell($id, $row, 11)['stringValue'] ?? ''));
                        $folded = function_exists('mb_strtolower') ? mb_strtolower($supplier, 'UTF-8') : strtolower($supplier);
                        $run[] = ['key' => $key, 'supplier' => $folded, 'missing' => $supplier === '', 'original' => $row];
                        $row++;
                    }
                    $last = $row - 1;
                    usort($run, static fn (array $a, array $b): int => ($a['missing'] <=> $b['missing'])
                        ?: strnatcmp($a['supplier'], $b['supplier']) ?: ($a['original'] <=> $b['original']));
                    foreach ($run as $offset => $wanted) {
                        $target = $start + $offset;
                        $current = null;
                        for ($r = $target; $r <= $last; $r++) {
                            if ($this->actualSortKey($id, $r, $date) === $wanted['key']) {
                                $current = $r;
                                break;
                            }
                        }
                        if ($current === null) {
                            throw new RuntimeException('Supplier ordering lost a stable position; no changes planned.');
                        }
                        if ($current > $target) {
                            $this->moveActualOrderUp($id, $current, $target);
                            $this->stats['sorted_rows']++;
                            $this->touch($id, $date);
                        }
                    }
                }
            }
        }
    }

    private function actualSortKey(int $id, int $row, string $date): ?string
    {
        $cell = $this->cell($id, $row, 18);
        if ($cell === null || ($cell['stringValue'] ?? null) === '') {
            return null;
        }
        $key = $cell['stringValue'] ?? null;
        if (! is_string($key) || ! preg_match('/^delivery:[1-9][0-9]*:line:[1-9][0-9]*$/D', $key)
            || $this->orderDate(['sheet' => $id, 'row' => $row]) !== $date) {
            throw new RuntimeException('Supplier ordering found a position outside its dated section.');
        }
        return $key;
    }

    /** Move one later row earlier; destinationIndex is measured before removal. */
    private function moveActualOrderUp(int $id, int $from, int $to): void
    {
        if ($to < 7 || $from <= $to) {
            throw new RuntimeException('Unsafe supplier row move; no changes planned.');
        }
        $this->requests[] = ['moveDimension' => ['source' => ['sheetId' => $id, 'dimension' => 'ROWS', 'startIndex' => $from - 1, 'endIndex' => $from], 'destinationIndex' => $to - 1]];
        $this->changedReferences[$id] = true;
        foreach (['rows', 'notes'] as $kind) {
            $map = $this->sheets[$id][$kind] ?? [];
            $moved = $map[$from] ?? null;
            for ($r = $from; $r > $to; $r--) {
                if (isset($map[$r - 1])) {
                    $map[$r] = $map[$r - 1];
                } else {
                    unset($map[$r]);
                }
            }
            if ($moved !== null) {
                $map[$to] = $moved;
            } else {
                unset($map[$to]);
            }
            $this->sheets[$id][$kind] = $map;
        }
    }

    private function date(string $value): DateTimeImmutable
    {
        if (! preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) {
            throw new RuntimeException('Invalid delivery date.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new RuntimeException('Invalid delivery date.');
        }
        return $date;
    }

    private function serial(string $date): int { return (int) $this->date('1899-12-30')->diff($this->date($date))->format('%r%a'); }
    private function dateFromSerial(int $serial): string { return $this->date('1899-12-30')->modify('+'.$serial.' days')->format('Y-m-d'); }
}
