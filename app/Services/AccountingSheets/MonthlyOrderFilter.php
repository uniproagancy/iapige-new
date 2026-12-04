<?php

declare(strict_types=1);

namespace App\Services\AccountingSheets;

/** Maintains a native header filter where a month has no existing order table or filter. */
final class MonthlyOrderFilter
{
    private const HEADER_ROW = 6;
    private const METHOD_COLUMN = 5;
    private const ORDER_COLUMNS = 29;
    private const METHOD_HEADER = 'გადახდის მეთოდი';
    private const FILTER_NOTE = 'აირჩიეთ გადახდის მეთოდი ფილტრიდან. შეკვეთები უკვე დალაგებულია დღეების მიხედვით.';

    public function plan(array $sheet, int $lastDayRow): array
    {
        $properties = $sheet['properties'];
        $columns = min(self::ORDER_COLUMNS, (int) $properties['gridProperties']['columnCount']);
        if ($lastDayRow <= self::HEADER_ROW || $columns <= self::METHOD_COLUMN
            || ($sheet['rows'][self::HEADER_ROW][self::METHOD_COLUMN]['stringValue'] ?? null) !== self::METHOD_HEADER) {
            return [];
        }

        $id = (int) $properties['sheetId'];
        $range = [
            'sheetId' => $id,
            'startRowIndex' => self::HEADER_ROW - 1,
            'endRowIndex' => $lastDayRow,
            'startColumnIndex' => 0,
            'endColumnIndex' => $columns,
        ];
        foreach ($sheet['tables'] ?? [] as $table) {
            if ($this->overlaps($table['range'] ?? [], $range)) {
                return []; // The table owns the header controls and selected views.
            }
        }

        $note = $sheet['notes'][self::HEADER_ROW][self::METHOD_COLUMN] ?? '';
        $existing = $sheet['basicFilter'] ?? null;
        if ($existing !== null) {
            $activeRange = $existing['range'] ?? [];
            if ($note !== self::FILTER_NOTE || ! empty($existing['sortSpecs'])
                || ($activeRange['startRowIndex'] ?? 0) !== $range['startRowIndex']
                || ($activeRange['startColumnIndex'] ?? 0) !== $range['startColumnIndex']
                || ($activeRange['endColumnIndex'] ?? null) !== $range['endColumnIndex']
                || ($activeRange['endRowIndex'] ?? $lastDayRow) === $lastDayRow) {
                return [];
            }

            // Reuse selections while the managed range grows or shrinks; never reapply a sort.
            return [['setBasicFilter' => ['filter' => array_replace($existing, ['range' => $range])]]];
        }

        $requests = [['setBasicFilter' => ['filter' => ['range' => $range]]]];
        if ($note === '') {
            $requests[] = ['updateCells' => [
                'start' => ['sheetId' => $id, 'rowIndex' => self::HEADER_ROW - 1, 'columnIndex' => self::METHOD_COLUMN],
                'rows' => [['values' => [['note' => self::FILTER_NOTE]]]],
                'fields' => 'note',
            ]];
        }

        return $requests;
    }

    private function overlaps(array $table, array $filter): bool
    {
        return ($table['startRowIndex'] ?? 0) < $filter['endRowIndex']
            && ($table['endRowIndex'] ?? PHP_INT_MAX) > $filter['startRowIndex']
            && ($table['startColumnIndex'] ?? 0) < $filter['endColumnIndex']
            && ($table['endColumnIndex'] ?? PHP_INT_MAX) > $filter['startColumnIndex'];
    }
}
