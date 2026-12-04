<?php

declare(strict_types=1);

namespace App\Services\AccountingSheets;

/** Keeps the established accounting grid coordinates independent of the review column. */
final class MonthlyOrderSheetLayout
{
    private const REVIEW = 6;
    private const KEY = 18;
    private const FIRST = 19;
    private const ORDER_NUMBER = 17; // The visible mirror is a formula, not the stored order number.
    private const REVIEW_NOTE = 'IAPI:';
    private const WRITEBACK_NOTE = 'IAPI:v2:';
    private const PRIOR_REVIEW_LABEL = 'ადრე ცხრილში: ';
    private const POSITION_KEY = '/^delivery:([1-9][0-9]*):line:[1-9][0-9]*$/D';

    private array $expanded = [];
    private array $titles = [];
    private array $saved = [];
    private array $trusted = [];
    private array $lineCounts = [];
    private array $firstDeliveryCounts = [];
    private array $firstOrderCounts = [];
    private array $writebackRows = [];

    /** @param list<int> $protectedTrustedSheetIds Worksheet IDs with independently verified G protection. */
    public function __construct(
        array $workbook,
        array $protectedTrustedSheetIds = [],
        private readonly ?string $bankWritebackKey = null,
        private readonly bool $preserveUnverifiedReviews = false,
    ) {
        foreach ($workbook['sheets'] as $id => $sheet) {
            $title = $sheet['properties']['title'];
            if (SheetsSyncPlanner::isManagedTitle($title)
                && ($sheet['rows'][6][self::REVIEW]['stringValue'] ?? null) === MonthlyOrderBankReview::HEADER) {
                $this->expanded[$id] = true;
                $this->titles[$title] = true;
                foreach ($sheet['rows'] as $row => $cells) {
                    $key = $cells[self::KEY + 1]['stringValue'] ?? '';
                    if (! preg_match(self::POSITION_KEY, $key, $parts)) {
                        continue;
                    }
                    $status = $cells[self::REVIEW]['stringValue'] ?? null;
                    $note = $sheet['notes'][$row][self::REVIEW] ?? null;
                    $this->saved[$key] = ['status' => $status, 'note' => $note, 'present' => $status !== null || $note !== null];
                }
            }
        }

        if ($bankWritebackKey !== null && $bankWritebackKey !== '') {
            foreach ($protectedTrustedSheetIds as $id) {
                if (is_int($id) && isset($this->expanded[$id])
                    && ($workbook['sheets'][$id]['properties']['sheetId'] ?? null) === $id) {
                    $this->trusted[$id] = true;
                }
            }
        }
        if ($this->trusted !== []) {
            $this->captureWritebackRows($workbook);
        }
    }

    /** @return list<array{delivery_id:int,order_number:string,decision:string,expected_version:string}> */
    public function sheetReviewDecisions(array $bankRows): array
    {
        $byDelivery = [];
        $duplicateDeliveries = [];
        foreach ($bankRows as $entry) {
            $deliveryId = $entry['delivery_id'] ?? null;
            if ($deliveryId === null) {
                continue;
            }
            if (isset($byDelivery[$deliveryId])) {
                $duplicateDeliveries[$deliveryId] = true;
            }
            $byDelivery[$deliveryId] = $entry;
        }

        $decisions = [];
        foreach ($this->writebackRows as $row) {
            $id = $row['delivery_id'];
            $key = $row['position_key'];
            $order = $row['order_number'];
            if (isset($duplicateDeliveries[$id]) || ($this->lineCounts[$key] ?? 0) !== 1
                || ($this->firstDeliveryCounts[$id] ?? 0) !== 1 || ($this->firstOrderCounts[$order] ?? 0) !== 1) {
                continue;
            }

            $entry = $byDelivery[$id] ?? [];
            $decision = MonthlyOrderBankReview::codeForLabel($row['label']);
            $version = $entry['review_version'] ?? null;
            $canDecide = match ($decision) {
                MonthlyOrderBankReview::CONFIRMED => $entry['can_approve'] ?? false,
                MonthlyOrderBankReview::REJECTED => $entry['can_reject'] ?? false,
                default => false,
            };
            if ($canDecide !== true || $decision === ($entry['status'] ?? null)
                || ! self::hasWritebackIdentity($entry, $order)) {
                continue;
            }
            $signature = explode("\n", $row['note'], 2)[0];
            if (! hash_equals($this->writebackNote($row['sheet_id'], $key, $order, $version), $signature)) {
                continue;
            }

            $decisions[] = [
                'delivery_id' => (int) $id, 'order_number' => $order, 'decision' => $decision, 'expected_version' => $version,
            ];
        }

        return $decisions;
    }

    private function captureWritebackRows(array $workbook): void
    {
        foreach ($workbook['sheets'] as $id => $sheet) {
            if (! SheetsSyncPlanner::isManagedTitle($sheet['properties']['title'])) {
                continue;
            }
            $offset = (int) isset($this->expanded[$id]);
            foreach ($sheet['rows'] as $row => $cells) {
                $key = self::literalString($cells[self::KEY + $offset] ?? []);
                if ($row <= 6 || $key === null || ! preg_match(self::POSITION_KEY, $key, $parts)) {
                    continue;
                }

                $this->lineCounts[$key] = ($this->lineCounts[$key] ?? 0) + 1;
                $first = $cells[self::FIRST + $offset] ?? [];
                if (array_key_exists('formulaValue', $first) || ! in_array($first['numberValue'] ?? null, [1, 1.0], true)) {
                    continue;
                }

                $delivery = (int) $parts[1];
                $this->firstDeliveryCounts[$delivery] = ($this->firstDeliveryCounts[$delivery] ?? 0) + 1;
                $order = self::literalString($cells[self::ORDER_NUMBER + $offset] ?? []);
                if ($order === null) {
                    continue;
                }
                $this->firstOrderCounts[$order] = ($this->firstOrderCounts[$order] ?? 0) + 1;

                if (! isset($this->trusted[$id])) {
                    continue;
                }
                $label = self::literalString($cells[self::REVIEW] ?? []);
                $note = $sheet['notes'][$row][self::REVIEW] ?? null;
                if ($label === null || ! is_string($note) || ! str_starts_with($note, self::WRITEBACK_NOTE)) {
                    continue;
                }

                $this->writebackRows[] = [
                    'sheet_id' => (int) $id, 'position_key' => $key, 'delivery_id' => $delivery,
                    'order_number' => $order, 'label' => $label, 'note' => $note,
                ];
            }
        }
    }

    private static function literalString(array $cell): ?string
    {
        $value = $cell['stringValue'] ?? null;

        return ! array_key_exists('formulaValue', $cell) && is_string($value) && $value !== '' ? $value : null;
    }

    private static function hasWritebackIdentity(array $entry, ?string $orderNumber): bool
    {
        $version = $entry['review_version'] ?? null;

        return $orderNumber !== null && ($entry['order_number'] ?? null) === $orderNumber
            && is_string($version) && $version !== ''
            && in_array($entry['status'] ?? null, [
                MonthlyOrderBankReview::PENDING, MonthlyOrderBankReview::CONFIRMED, MonthlyOrderBankReview::REJECTED,
            ], true)
            && MonthlyOrderBankReview::reportStatus($entry) !== MonthlyOrderBankReview::NOT_APPLICABLE;
    }

    private function writebackNote(int $sheetId, string $key, string $orderNumber, string $version): string
    {
        $message = json_encode([self::WRITEBACK_NOTE, $sheetId, $key, $orderNumber, $version], JSON_THROW_ON_ERROR);

        return self::WRITEBACK_NOTE.hash_hmac('sha256', $message, (string) $this->bankWritebackKey);
    }

    private static function withPriorReviewHint(string $signature, ?array $old, string $siteLabel): string
    {
        $oldNote = $old['note'] ?? null;
        if (! is_string($oldNote)) {
            return $signature;
        }

        $decisions = [
            MonthlyOrderBankReview::LABELS[MonthlyOrderBankReview::CONFIRMED],
            MonthlyOrderBankReview::LABELS[MonthlyOrderBankReview::REJECTED],
        ];
        $oldLabel = $old['status'] ?? null;
        if (preg_match('/\AIAPI:[a-f0-9]{64}\z/', $oldNote) && $oldLabel !== $siteLabel
            && in_array($oldLabel, $decisions, true)) {
            return $signature."\n".self::PRIOR_REVIEW_LABEL.$oldLabel;
        }

        [$oldSignature, $hint] = array_pad(explode("\n", $oldNote, 2), 2, null);
        $allowedHints = array_map(static fn (string $label): string => self::PRIOR_REVIEW_LABEL.$label, $decisions);

        return hash_equals($signature, $oldSignature) && in_array($hint, $allowedHints, true) ? $signature."\n".$hint : $signature;
    }

    public function logicalWorkbook(array $workbook): array
    {
        foreach ($workbook['sheets'] as $id => &$sheet) {
            $expanded = isset($this->expanded[$id]);
            foreach ($sheet['rows'] as $r => $cells) {
                $row = [];
                foreach ($cells as $column => $cell) {
                    if ($expanded && $column === self::REVIEW) {
                        continue;
                    }
                    if (isset($cell['formulaValue'])) {
                        $cell['formulaValue'] = $this->formula($cell['formulaValue'], $expanded, -1);
                    }
                    $row[$column - (int) ($expanded && $column > self::REVIEW)] = $cell;
                }
                $sheet['rows'][$r] = $row;
            }
            if (! $expanded) {
                continue;
            }
            foreach (['notes', 'hiddenColumns'] as $key) {
                if ($key === 'notes') {
                    foreach ($sheet[$key] ?? [] as $r => $values) {
                        $sheet[$key][$r] = $this->logicalColumns($values);
                    }
                } else {
                    $sheet[$key] = $this->logicalColumns($sheet[$key] ?? []);
                }
            }
            --$sheet['properties']['gridProperties']['columnCount'];
            foreach ($sheet['tables'] ?? [] as $index => $table) {
                $sheet['tables'][$index]['range'] = $this->logicalRange($table['range']);
            }
            if (! empty($sheet['basicFilter'])) {
                $sheet['basicFilter']['range'] = $this->logicalRange($sheet['basicFilter']['range']);
            }
        }
        unset($sheet);

        return $workbook;
    }

    private function logicalColumns(array $values): array
    {
        $result = [];
        foreach ($values as $column => $value) {
            if ($column !== self::REVIEW) {
                $result[$column - (int) ($column > self::REVIEW)] = $value;
            }
        }

        return $result;
    }

    private function logicalRange(array $range): array
    {
        foreach (['startColumnIndex', 'endColumnIndex'] as $key) {
            if (($range[$key] ?? 0) > self::REVIEW) {
                --$range[$key];
            }
        }

        return $range;
    }

    public function plannedRequests(array $requests, array $sheets, ?array $bankRows): array
    {
        $physical = [];
        foreach ($requests as $request) {
            array_push($physical, ...$this->physicalRequests($request));
        }
        if ($bankRows === null) {
            return $physical;
        }

        $byDelivery = array_column($bankRows, null, 'delivery_id');
        $marked = [];
        foreach ($this->saved as $key => $record) {
            if (is_string($record['note']) && str_starts_with($record['note'], self::REVIEW_NOTE)
                && ! str_starts_with($record['note'], self::WRITEBACK_NOTE)) {
                $delivery = explode(':', $key)[1];
                $marked[$delivery] = $record;
            }
        }
        foreach ($sheets as $id => $sheet) {
            if (! SheetsSyncPlanner::isManagedTitle($sheet['properties']['title'])) {
                continue;
            }
            if ($this->preserveUnverifiedReviews && isset($this->expanded[$id]) && ! isset($this->trusted[$id])) {
                continue;
            }
            if (! isset($this->expanded[$id])) {
                array_push($physical, ...$this->insertReviewColumn($id, $sheet['rows'][5][0]['stringValue'] ?? null));
            }
            foreach ($sheet['rows'] as $row => $cells) {
                $key = $cells[self::KEY]['stringValue'] ?? '';
                if (! preg_match(self::POSITION_KEY, $key, $parts) || ! isset($byDelivery[$parts[1]])) {
                    continue;
                }
                $entry = $byDelivery[$parts[1]];
                $old = $this->saved[$key] ?? null;
                if ((float) ($cells[self::FIRST]['numberValue'] ?? 0) !== 1.0) {
                    if ($old['present'] ?? false) {
                        array_push($physical, ...$this->writeReview($id, (int) $row, null, null, false));
                    }
                    continue;
                }
                $reportStatus = MonthlyOrderBankReview::reportStatus($entry);
                $status = ['stringValue' => MonthlyOrderBankReview::LABELS[$reportStatus]];
                $editable = $reportStatus !== MonthlyOrderBankReview::NOT_APPLICABLE;
                if (isset($this->trusted[$id]) && ($entry['status'] ?? null) !== MonthlyOrderBankReview::NOT_APPLICABLE) {
                    $orderNumber = self::literalString($cells[self::ORDER_NUMBER] ?? []);
                    $editable = self::hasWritebackIdentity($entry, $orderNumber)
                        && (($entry['can_approve'] ?? false) === true || ($entry['can_reject'] ?? false) === true);
                    $mark = $editable ? self::withPriorReviewHint(
                        $this->writebackNote((int) $id, $key, $orderNumber, $entry['review_version']),
                        $old,
                        $status['stringValue'],
                    ) : null;
                } else {
                    $mark = $editable ? self::REVIEW_NOTE.hash('sha256', json_encode([
                        $parts[1], $entry['bank'] ?? null, $entry['payment_code'] ?? null, $entry['amount_cents'] ?? null,
                        $entry['status'] ?? null, $entry['reviewed_at'] ?? null,
                    ], JSON_THROW_ON_ERROR)) : null;
                    $previous = $marked[$parts[1]] ?? null;
                    if ($editable && ($previous['note'] ?? null) === $mark
                        && in_array($previous['status'] ?? null, MonthlyOrderBankReview::decisionOptions(), true)) {
                        $status = ['stringValue' => $previous['status']];
                    }
                }
                if (! isset($this->expanded[$id]) || ($old['status'] ?? null) !== ($status['stringValue'] ?? null)
                    || ($old['note'] ?? null) !== $mark) {
                    array_push($physical, ...$this->writeReview($id, (int) $row, $status, $mark, $editable));
                }
            }
        }

        return $physical;
    }

    private function physicalRequests(array $request): array
    {
        if (isset($request['cutPaste'])) {
            $move = $request['cutPaste'];
            $from = $move['source'];
            $to = $move['destination'];
            $left = $from['startColumnIndex'] ?? 0;
            if ($left < self::REVIEW && ($from['endColumnIndex'] ?? 0) > self::REVIEW
                && isset($this->expanded[$from['sheetId']]) !== isset($this->expanded[$to['sheetId']])) {
                $first = $second = $move;
                $first['source']['endColumnIndex'] = self::REVIEW;
                $second['source']['startColumnIndex'] = self::REVIEW;
                $second['destination']['columnIndex'] += self::REVIEW - $left;
                $split = [$this->translate(['cutPaste' => $first]), $this->translate(['cutPaste' => $second])];
                if (isset($this->expanded[$from['sheetId']])) {
                    array_push($split, ...$this->writeReview($from['sheetId'], $from['startRowIndex'] + 1, null, null, false));
                }

                return $split;
            }
        }
        if (isset($request['updateCells']['range'])) {
            $edit = $request['updateCells'];
            $range = $edit['range'];
            $start = $range['startColumnIndex'] ?? 0;
            $end = $range['endColumnIndex'] ?? 0;
            if (isset($this->expanded[$range['sheetId']]) && $start < self::REVIEW && self::REVIEW < $end) {
                $left = $right = $edit;
                $left['range']['endColumnIndex'] = self::REVIEW;
                $right['range']['startColumnIndex'] = self::REVIEW;
                foreach ($edit['rows'] ?? [] as $index => $row) {
                    $left['rows'][$index]['values'] = array_slice($row['values'], 0, self::REVIEW - $start);
                    $right['rows'][$index]['values'] = array_slice($row['values'], self::REVIEW - $start);
                }

                return [$this->translate(['updateCells' => $left]), $this->translate(['updateCells' => $right])];
            }
        }

        return [$this->translate($request)];
    }

    private function translate(array $node, ?int $inheritedSheet = null): array
    {
        $id = $node['sheetId'] ?? $node['range']['sheetId'] ?? $node['ranges'][0]['sheetId'] ?? $inheritedSheet;
        $expanded = $id !== null && isset($this->expanded[$id]);
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                // Filter criteria are read from Sheets with physical column indices.
                if (! in_array($key, ['criteria', 'filterSpecs', 'sortSpecs'], true)) {
                    $node[$key] = $this->translate($value, $id);
                }
            } elseif ($key === 'formulaValue' && is_string($value)) {
                $node[$key] = $this->formula($value, $expanded, 1);
            } elseif ($key === 'userEnteredValue' && is_string($value) && str_starts_with($value, '=')) {
                $node[$key] = $this->formula($value, $expanded, 1);
            }
        }
        if (! $expanded) {
            return $node;
        }
        foreach (['startColumnIndex', 'columnIndex'] as $key) {
            if (isset($node[$key]) && $node[$key] >= self::REVIEW) {
                ++$node[$key];
            }
        }
        if (($node['endColumnIndex'] ?? 0) > self::REVIEW) {
            ++$node['endColumnIndex'];
        }
        if (($node['dimension'] ?? null) === 'COLUMNS') {
            if (isset($node['startIndex']) && $node['startIndex'] >= self::REVIEW) {
                ++$node['startIndex'];
            }
            if (($node['endIndex'] ?? 0) > self::REVIEW) {
                ++$node['endIndex'];
            }
        }

        return $node;
    }

    private function formula(string $formula, bool $sameSheet, int $direction): string
    {
        $pattern = <<<'REGEX'
~"(?:[^"]|"")*"|(?<![\w.$])(?:(?<sheet>'(?:[^']|'')+'|[A-Za-z_][\w.]*)!)?(?<first>\$?[A-Z]{1,3})(?<row>\$?\d+)?(?::(?<last>\$?[A-Z]{1,3})(?<end>\$?\d+)?)?(?![\w.$(!])~u
REGEX;
        return preg_replace_callback($pattern, function (array $match) use ($sameSheet, $direction): string {
            if (str_starts_with($match[0], '"') || (! ($match['row'] ?? '') && ! ($match['last'] ?? ''))) {
                return $match[0];
            }
            $prefix = $match['sheet'] ?? '';
            $title = str_starts_with($prefix, "'") ? str_replace("''", "'", substr($prefix, 1, -1)) : $prefix;
            if ($prefix === '' ? ! $sameSheet : ! isset($this->titles[$title])) {
                return $match[0];
            }
            $first = $this->referenceColumn($match['first'], $direction);
            $last = empty($match['last']) ? '' : ':'.$this->referenceColumn($match['last'], $direction).($match['end'] ?? '');

            return ($prefix === '' ? '' : $prefix.'!').$first.($match['row'] ?? '').$last;
        }, $formula) ?? $formula;
    }

    private function referenceColumn(string $letters, int $direction): string
    {
        $absolute = str_starts_with($letters, '$');
        $column = 0;
        foreach (str_split(ltrim($letters, '$')) as $letter) {
            $column = $column * 26 + ord($letter) - 64;
        }
        if ($column < ($direction > 0 ? self::REVIEW + 1 : self::REVIEW + 2)) {
            return $letters;
        }
        $result = '';
        for ($column += $direction; $column > 0; $column = intdiv($column - 1, 26)) {
            $result = chr(65 + ($column - 1) % 26).$result;
        }

        return ($absolute ? '$' : '').$result;
    }

    private function insertReviewColumn(int $id, ?string $instructions): array
    {
        $header = $this->range($id, 6);
        $method = $header;
        --$method['startColumnIndex'];
        --$method['endColumnIndex'];
        $dimension = ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => self::REVIEW, 'endIndex' => self::REVIEW + 1];
        $requests = [
            ['insertDimension' => ['range' => $dimension, 'inheritFromBefore' => true]],
            ['copyPaste' => ['source' => $method, 'destination' => $header, 'pasteType' => 'PASTE_FORMAT']],
            ['updateCells' => ['range' => $header, 'rows' => [['values' => [['userEnteredValue' => ['stringValue' => MonthlyOrderBankReview::HEADER]]]]], 'fields' => 'userEnteredValue']],
            ['updateDimensionProperties' => ['range' => $dimension, 'properties' => ['pixelSize' => 160, 'hiddenByUser' => false], 'fields' => 'pixelSize,hiddenByUser']],
        ];
        if ($instructions !== null && (str_starts_with($instructions, 'ყვითელი: G —') || str_starts_with($instructions, 'G — შესყიდვის ფასი'))) {
            $instructions = strtr($instructions, ['G —' => 'H —', 'I —' => 'J —', 'J —' => 'K —', 'K —' => 'L —', 'F / J / K' => 'F / K / L']);
            $requests[] = ['updateCells' => [
                'start' => ['sheetId' => $id, 'rowIndex' => 4, 'columnIndex' => 0],
                'rows' => [['values' => [['userEnteredValue' => ['stringValue' => $instructions]]]]],
                'fields' => 'userEnteredValue',
            ]];
        }
        foreach ([
            MonthlyOrderBankReview::CONFIRMED => [0.80, 0.93, 0.84],
            MonthlyOrderBankReview::REJECTED => [0.98, 0.82, 0.83],
            MonthlyOrderBankReview::PENDING => [1, 0.94, 0.80],
            MonthlyOrderBankReview::NOT_APPLICABLE => [0.91, 0.93, 0.95],
        ] as $status => [$red, $green, $blue]) {
            $range = $this->range($id, 7);
            unset($range['endRowIndex']);
            $requests[] = ['addConditionalFormatRule' => ['index' => 0, 'rule' => [
                'ranges' => [$range], 'booleanRule' => [
                    'condition' => ['type' => 'TEXT_EQ', 'values' => [['userEnteredValue' => MonthlyOrderBankReview::LABELS[$status]]]],
                    'format' => ['backgroundColor' => compact('red', 'green', 'blue'), 'textFormat' => ['bold' => true]],
                ],
            ]]];
        }

        return $requests;
    }

    private function writeReview(int $id, int $row, ?array $status, ?string $note, bool $editable): array
    {
        $range = $this->range($id, $row);
        $cell = array_filter(['userEnteredValue' => $status, 'note' => $note], static fn ($value): bool => $value !== null);
        $validation = ['range' => $range];
        if ($editable) {
            $validation['rule'] = ['condition' => ['type' => 'ONE_OF_LIST', 'values' => array_map(
                static fn (string $option): array => ['userEnteredValue' => $option], MonthlyOrderBankReview::decisionOptions()
            )], 'strict' => true, 'showCustomUi' => true];
        }

        return [
            ['updateCells' => ['range' => $range, 'rows' => [['values' => [$cell === [] ? new \stdClass : $cell]]], 'fields' => 'userEnteredValue,note']],
            ['setDataValidation' => $validation],
        ];
    }

    private function range(int $id, int $row): array
    {
        return ['sheetId' => $id, 'startRowIndex' => $row - 1, 'endRowIndex' => $row,
            'startColumnIndex' => self::REVIEW, 'endColumnIndex' => self::REVIEW + 1];
    }
}
