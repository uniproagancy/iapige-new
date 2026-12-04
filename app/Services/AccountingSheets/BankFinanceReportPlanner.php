<?php

declare(strict_types=1);

namespace App\Services\AccountingSheets;

use DateTimeImmutable;
use RuntimeException;
use stdClass;

/** Plans two generated views without changing any existing order or expense tab. */
final class BankFinanceReportPlanner
{
    public const BANK_SHEET_ID = 1463308375;
    public const OPERATOR_SHEET_ID = 1463308376;
    public const BANK_TITLE = 'ბანკის ჩარიცხვები';
    public const OPERATOR_TITLE = 'ოპერატორის საკომისიო';

    private const HEADER = 6;
    private const FIRST_ROW = 7;
    private const ROW_BLOCK = 1000;
    private const REVIEW_LABELS = ['pending' => 'შესამოწმებელია', 'confirmed' => 'დადასტურებულია', 'rejected' => 'უარყოფილია', 'not_applicable' => 'არ ვრცელდება'];
    private const DELIVERY_LABELS = [
        'active' => 'ჩასაბარებელი', 'picked_up' => 'აღებულია', 'delivered' => 'ჩაბარებულია',
        'held' => 'შეჩერებულია', 'cancelled' => 'გაუქმებულია', 'inactive' => 'არააქტიურია',
    ];
    private const BANK_LABELS = ['bog' => 'საქართველოს ბანკი', 'tbc' => 'თიბისი', 'credo' => 'კრედო'];
    private const TYPE_LABELS = ['transfer' => 'საბანკო გადარიცხვა', 'installment' => 'ონლაინ განვადება'];
    private const BANK_HEADERS = ['მიწოდების თარიღი', 'ბანკი', 'გადახდის მეთოდი', 'შეკვეთის ნომერი', 'კლიენტი', 'ოპერატორი', 'თანხა', 'მიწოდების სტატუსი', 'შემოწმების სტატუსი', 'შემოწმების კომენტარი'];
    private const OPERATOR_HEADERS = ['თვე', 'ოპერატორი', 'შეკვეთები', 'გაყიდვები საკომისიოსთვის', 'საკომისიო 2%'];
    private const BANK_NOTE = 'სტატუსი და კომენტარი ავტომატურად მოდის საიტიდან. თანხა დაადასტურეთ ან უარყავით საიტის „გადახდები“ გვერდზე.';
    private const OPERATOR_NOTE = 'ოპერატორზე მიკუთვნებული, გადახდილი და დასრულებული პროდუქტის გაყიდვების 2%, განვადების დანამატისა და მიწოდების საფასურის გარეშე.';

    public static function isManagedTitle(string $title): bool
    {
        return $title === self::BANK_TITLE || $title === self::OPERATOR_TITLE;
    }

    public static function isManagedSheetId(int $id): bool
    {
        return $id === self::BANK_SHEET_ID || $id === self::OPERATOR_SHEET_ID;
    }

    /**
     * Bank rows and calendar-month commission rows must be complete, authoritative snapshots.
     *
     * @return array{requests:array,stats:array,warnings:array}
     */
    public function plan(array $workbook, array $bankRows, array $operatorMonths): array
    {
        $sheets = $workbook['sheets'] ?? [];
        $this->validateSheets($sheets);
        $bank = $this->bankRows($bankRows);
        $operators = $this->operatorRows($operatorMonths);
        $bankPlan = $this->planSheet($sheets[self::BANK_SHEET_ID] ?? null, self::BANK_SHEET_ID, $bank);
        $operatorPlan = $this->planSheet($sheets[self::OPERATOR_SHEET_ID] ?? null, self::OPERATOR_SHEET_ID, $operators);

        return [
            'requests' => array_merge($bankPlan, $operatorPlan),
            'stats' => ['bank_report_rows' => count($bank), 'operator_report_rows' => count($operators)],
            'warnings' => [],
        ];
    }

    private function validateSheets(array $sheets): void
    {
        $expected = [self::BANK_SHEET_ID => self::BANK_TITLE, self::OPERATOR_SHEET_ID => self::OPERATOR_TITLE];
        foreach ($sheets as $id => $sheet) {
            $id = (int) $id;
            $properties = $sheet['properties'] ?? [];
            $title = $properties['title'] ?? '';
            if ((self::isManagedTitle($title) || self::isManagedSheetId($id))
                && (($expected[$id] ?? null) !== $title || (int) ($properties['sheetId'] ?? -1) !== $id)) {
                throw new RuntimeException('A bank finance report worksheet conflicts with an existing tab. Review its sheet ID and title before proceeding.');
            }
        }
        foreach ($expected as $id => $title) {
            if (! isset($sheets[$id])) {
                continue;
            }
            $sheet = $sheets[$id];
            $headers = $id === self::BANK_SHEET_ID ? self::BANK_HEADERS : self::OPERATOR_HEADERS;
            $grid = $sheet['properties']['gridProperties'] ?? [];
            if (($grid['rowCount'] ?? 0) < self::FIRST_ROW || ($grid['columnCount'] ?? 0) < count($headers)) {
                throw new RuntimeException('A bank finance report worksheet has an unexpected grid.');
            }
            foreach ($headers as $column => $header) {
                if (($sheet['rows'][self::HEADER][$column]['stringValue'] ?? null) !== $header) {
                    throw new RuntimeException('A bank finance report worksheet has unexpected headers.');
                }
            }
        }
    }

    private function bankRows(array $entries): array
    {
        $bankOrder = array_flip(array_keys(self::BANK_LABELS));
        $typeOrder = array_flip(array_keys(self::TYPE_LABELS));
        $rows = [];
        foreach ($entries as $entry) {
            $bank = $entry['bank'] ?? '';
            $type = $entry['type'] ?? '';
            $reviewStatus = $entry['status'] ?? '';
            $deliveryStatus = $entry['delivery_status'] ?? 'active';
            if (! is_string($bank) || ! is_string($type) || ! isset(self::REVIEW_LABELS[$reviewStatus], self::DELIVERY_LABELS[$deliveryStatus])
                || ! is_int($entry['amount_cents'] ?? null) || $entry['amount_cents'] < 0
                || ! is_string($entry['order_number'] ?? null) || trim($entry['order_number']) === '') {
                throw new RuntimeException('Invalid bank report source row.');
            }

            $date = $this->serial($entry['date'] ?? null);
            $method = $entry['payment_label'] ?? self::TYPE_LABELS[$type] ?? '—';
            if (! isset($bankOrder[$bank]) || $deliveryStatus === 'cancelled') {
                $reviewStatus = 'not_applicable';
            }
            $rows[] = [
                'sort' => [$bankOrder[$bank] ?? 3, $typeOrder[$type] ?? 2, $method, $date, $entry['order_number']],
                'cells' => [
                    $this->number($date),
                    $this->text($entry['bank_label'] ?? self::BANK_LABELS[$bank] ?? '—'),
                    $this->text($method),
                    $this->text($entry['order_number']),
                    $this->text($entry['customer_name'] ?? '—'),
                    $this->text($entry['operator_name'] ?? '—'),
                    $this->number($entry['amount_cents'] / 100),
                    $this->text(self::DELIVERY_LABELS[$deliveryStatus]),
                    $this->text(self::REVIEW_LABELS[$reviewStatus]),
                    $this->text($entry['comment'] ?? ''),
                ],
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        return array_column($rows, 'cells');
    }

    private function operatorRows(array $months): array
    {
        krsort($months, SORT_STRING);
        $rows = [];
        foreach ($months as $month => $entries) {
            $date = $this->serial($month.'-01');
            if (! is_array($entries)) {
                throw new RuntimeException('Invalid operator commission source month.');
            }
            $monthRows = [];
            foreach ($entries as $entry) {
                $operator = $entry['operator_name'] ?? '';
                $orders = $entry['orders'] ?? null;
                $base = $entry['base_cents'] ?? null;
                $commission = $entry['commission_cents'] ?? null;
                if (! is_string($operator) || trim($operator) === '' || ! is_int($orders) || $orders < 0
                    || ! is_int($base) || $base < 0 || ! is_int($commission) || $commission < 0) {
                    throw new RuntimeException('Invalid monthly operator commission source row.');
                }
                $monthRows[] = [
                    'sort' => [$operator, (int) ($entry['operator_id'] ?? 0)],
                    'cells' => [$this->number($date), $this->text($operator), $this->number($orders),
                        $this->number($base / 100), $this->number($commission / 100)],
                ];
            }
            usort($monthRows, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
            array_push($rows, ...array_column($monthRows, 'cells'));
        }

        return $rows;
    }

    private function planSheet(?array $sheet, int $id, array $desired): array
    {
        $bank = $id === self::BANK_SHEET_ID;
        $headers = $bank ? self::BANK_HEADERS : self::OPERATOR_HEADERS;
        $width = count($headers);
        $height = (int) ($sheet['properties']['gridProperties']['rowCount'] ?? 0);
        $last = self::HEADER + count($desired);
        $capacity = max($height, self::ROW_BLOCK * max(1, (int) ceil(($last + 1) / self::ROW_BLOCK)));
        $requests = [];
        if ($sheet === null) {
            $requests = $this->newSheet($id, $bank, $headers, $capacity);
        } elseif ($height < $capacity) {
            $requests[] = ['appendDimension' => ['sheetId' => $id, 'dimension' => 'ROWS', 'length' => $capacity - $height]];
        }
        if ($height < $capacity) {
            array_push($requests, ...$this->bodyFormat($id, $bank, max(self::FIRST_ROW, $height + 1), $capacity));
        }
        $filter = $sheet['basicFilter'] ?? [];
        if ($sheet === null || $height < $capacity || (array_key_exists('basicFilter', $sheet) && ! $this->matchingFilter($filter, $capacity, $width))) {
            $filter['range'] = $this->grid($id, self::HEADER, $capacity, 0, $width);
            $requests[] = ['setBasicFilter' => ['filter' => $filter]];
        }
        if (! $bank) {
            $summary = [['formulaValue' => '=SUBTOTAL(109,C7:C)'], ['formulaValue' => '=SUBTOTAL(109,D7:D)'], ['formulaValue' => '=SUBTOTAL(109,E7:E)']];
            if (! $this->sameRow($sheet['rows'][4] ?? [], $summary, 2)) {
                $requests[] = $this->writeCells($id, 4, 2, [$summary]);
            }
        }

        $existing = $sheet['rows'] ?? [];
        $start = self::FIRST_ROW;
        $pending = [];
        foreach ($desired as $index => $row) {
            $current = self::FIRST_ROW + $index;
            if ($this->sameRow($existing[$current] ?? [], $row)) {
                if ($pending !== []) {
                    $requests[] = $this->writeCells($id, $start, 0, $pending);
                    $pending = [];
                }
                continue;
            }
            if ($pending === []) {
                $start = $current;
            }
            $pending[] = $row;
        }
        if ($pending !== []) {
            $requests[] = $this->writeCells($id, $start, 0, $pending);
        }
        $lastOld = $last;
        foreach ($existing as $row => $cells) {
            if ($row > $last && array_filter($cells, static fn (array $cell, int $col): bool => $col < $width && $cell !== [] && $cell !== ['stringValue' => ''], ARRAY_FILTER_USE_BOTH) !== []) {
                $lastOld = max($lastOld, $row);
            }
        }
        if ($lastOld > $last) {
            $requests[] = ['repeatCell' => ['range' => $this->grid($id, $last + 1, $lastOld, 0, $width), 'cell' => new stdClass, 'fields' => 'userEnteredValue']];
        }

        return $requests;
    }

    private function matchingFilter(array $filter, int $height, int $width): bool
    {
        $range = $filter['range'] ?? [];

        return ($range['startRowIndex'] ?? 0) === self::HEADER - 1
            && ($range['endRowIndex'] ?? $height) === $height
            && ($range['startColumnIndex'] ?? 0) === 0
            && ($range['endColumnIndex'] ?? $width) === $width;
    }

    private function sameRow(array $actual, array $desired, int $column = 0): bool
    {
        foreach ($desired as $offset => $value) {
            $prior = $actual[$column + $offset] ?? [];
            if (isset($value['numberValue'], $prior['numberValue']) && (float) $value['numberValue'] === (float) $prior['numberValue']) {
                continue;
            }
            if ($value === ['stringValue' => ''] && $prior === []) {
                continue;
            }
            if ($prior !== $value) {
                return false;
            }
        }

        return true;
    }

    private function newSheet(int $id, bool $bank, array $headers, int $height): array
    {
        $title = $bank ? self::BANK_TITLE : self::OPERATOR_TITLE;
        $note = $bank ? self::BANK_NOTE : self::OPERATOR_NOTE;
        $width = count($headers);
        $requests = [
            ['addSheet' => ['properties' => ['sheetId' => $id, 'title' => $title,
                'gridProperties' => ['rowCount' => $height, 'columnCount' => $width, 'frozenRowCount' => self::HEADER, 'hideGridlines' => true]]]],
            ['mergeCells' => ['range' => $this->grid($id, 2, 3, 0, $width), 'mergeType' => 'MERGE_ROWS']],
            $this->writeCells($id, 2, 0, [[$this->text($title)], [$this->text($note)]]),
            $this->writeCells($id, self::HEADER, 0, [array_map(fn (string $header): array => $this->text($header), $headers)]),
            $this->format($id, 2, 2, 0, $width, array_replace_recursive($this->band(), ['textFormat' => ['fontSize' => 15]])),
            $this->format($id, 3, 3, 0, $width, ['wrapStrategy' => 'WRAP', 'verticalAlignment' => 'MIDDLE']),
            $this->format($id, self::HEADER, self::HEADER, 0, $width, $this->band()),
            ['addProtectedRange' => ['protectedRange' => ['range' => ['sheetId' => $id], 'warningOnly' => true, 'description' => $note]]],
        ];
        foreach (($bank ? [124, 146, 235, 160, 170, 165, 111, 151, 151, 295] : [111, 229, 118, 223, 158]) as $column => $size) {
            $requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => $column, 'endIndex' => $column + 1], 'properties' => ['pixelSize' => $size], 'fields' => 'pixelSize']];
        }
        foreach ([2 => 36, 3 => 37, 4 => 32, self::HEADER => 40] as $row => $size) {
            $requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'ROWS', 'startIndex' => $row - 1, 'endIndex' => $row], 'properties' => ['pixelSize' => $size], 'fields' => 'pixelSize']];
        }
        if (! $bank) {
            $requests[] = ['mergeCells' => ['range' => $this->grid($id, 4, 4, 0, 2), 'mergeType' => 'MERGE_ROWS']];
            $requests[] = $this->writeCells($id, 4, 0, [[$this->text('გაფილტრული ჯამი')]]);
            $requests[] = $this->format($id, 4, 4, 0, $width, ['backgroundColor' => $this->rgb(220, 239, 240), 'textFormat' => ['bold' => true], 'verticalAlignment' => 'MIDDLE']);
            $requests[] = $this->numberFormat($id, 4, 4, 3, 5, 'NUMBER', $this->moneyPattern());
        } else {
            array_push($requests, ...$this->bankStatusRules($id));
        }

        return $requests;
    }

    private function bankStatusRules(int $id): array
    {
        $green = [[205, 236, 213], [18, 75, 43]];
        $red = [[248, 215, 218], [140, 36, 48]];
        $formats = [
            7 => [self::DELIVERY_LABELS['delivered'] => $green, self::DELIVERY_LABELS['cancelled'] => $red,
                self::DELIVERY_LABELS['held'] => [[228, 208, 250], [96, 35, 161]]],
            8 => [self::REVIEW_LABELS['confirmed'] => $green, self::REVIEW_LABELS['rejected'] => $red,
                self::REVIEW_LABELS['not_applicable'] => [[232, 235, 239], [82, 96, 112]]],
        ];
        $requests = [];
        foreach ($formats as $column => $labels) {
            $letter = chr(65 + $column);
            foreach ($labels as $label => [$background, $foreground]) {
                $requests[] = ['addConditionalFormatRule' => ['index' => 0, 'rule' => [
                    'ranges' => [['sheetId' => $id, 'startRowIndex' => self::FIRST_ROW - 1, 'startColumnIndex' => $column, 'endColumnIndex' => $column + 1]],
                    'booleanRule' => [
                        'condition' => ['type' => 'CUSTOM_FORMULA', 'values' => [['userEnteredValue' => '=$'.$letter.'7="'.$label.'"']]],
                        'format' => ['backgroundColor' => $this->rgb(...$background), 'textFormat' => ['foregroundColor' => $this->rgb(...$foreground), 'bold' => true]],
                    ],
                ]]];
            }
        }

        return $requests;
    }

    private function bodyFormat(int $id, bool $bank, int $from, int $to): array
    {
        $requests = [
            $this->format($id, $from, $to, 0, $bank ? 10 : 5, ['verticalAlignment' => 'MIDDLE', 'wrapStrategy' => 'WRAP']),
            $this->numberFormat($id, $from, $to, 0, 1, 'DATE', $bank ? 'dd.mm.yyyy' : 'mm.yyyy'),
            $this->numberFormat($id, $from, $to, $bank ? 6 : 3, $bank ? 7 : 5, 'NUMBER', $this->moneyPattern()),
        ];

        return $requests;
    }

    private function band(): array
    {
        return ['backgroundColor' => $this->rgb(37, 51, 66), 'textFormat' => ['bold' => true, 'foregroundColor' => $this->rgb(255, 255, 255)], 'wrapStrategy' => 'WRAP', 'verticalAlignment' => 'MIDDLE'];
    }

    private function format(int $id, int $from, int $to, int $startCol, int $endCol, array $format): array
    {
        return ['repeatCell' => ['range' => $this->grid($id, $from, $to, $startCol, $endCol), 'cell' => ['userEnteredFormat' => $format], 'fields' => 'userEnteredFormat']];
    }

    private function numberFormat(int $id, int $from, int $to, int $startCol, int $endCol, string $type, string $pattern): array
    {
        return ['repeatCell' => ['range' => $this->grid($id, $from, $to, $startCol, $endCol), 'cell' => ['userEnteredFormat' => ['numberFormat' => ['type' => $type, 'pattern' => $pattern]]], 'fields' => 'userEnteredFormat.numberFormat']];
    }

    private function writeCells(int $id, int $start, int $column, array $rows): array
    {
        return ['updateCells' => [
            'range' => $this->grid($id, $start, $start + count($rows) - 1, $column, $column + count($rows[0])),
            'fields' => 'userEnteredValue',
            'rows' => array_map(static fn (array $row): array => ['values' => array_map(static fn (array $cell): array => ['userEnteredValue' => $cell], $row)], $rows),
        ]];
    }

    private function grid(int $id, int $from, int $to, int $startCol, int $endCol): array
    {
        return ['sheetId' => $id, 'startRowIndex' => $from - 1, 'endRowIndex' => $to, 'startColumnIndex' => $startCol, 'endColumnIndex' => $endCol];
    }

    private function serial(mixed $input): int
    {
        $date = is_string($input) ? DateTimeImmutable::createFromFormat('!Y-m-d', $input) : false;
        if ($date === false || $date->format('Y-m-d') !== $input) {
            throw new RuntimeException('Invalid bank finance report source date.');
        }

        return (int) (new DateTimeImmutable('1899-12-30'))->diff($date)->format('%r%a');
    }

    private function text(string $value): array
    {
        return ['stringValue' => $value];
    }

    private function number(int|float $value): array
    {
        return ['numberValue' => $value];
    }

    private function rgb(int $red, int $green, int $blue): array
    {
        return ['red' => $red / 255, 'green' => $green / 255, 'blue' => $blue / 255];
    }

    private function moneyPattern(): string
    {
        return '#,##0.00 "₾";[Red]-#,##0.00 "₾";0.00 "₾"';
    }
}
