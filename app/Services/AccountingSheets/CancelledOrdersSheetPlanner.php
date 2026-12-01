<?php

declare(strict_types=1);

namespace App\Services\AccountingSheets;

use DateTimeImmutable;
use RuntimeException;

/** Maintains the separate, non-revenue list of actual cancelled positions. */
final class CancelledOrdersSheetPlanner
{
    public const SHEET_ID = 2031010458;
    public const TITLE = 'გაუქმება-დაბრუნებები';
    public const ARCHIVE_TITLE = 'გაუქმებების ისტორია';

    private const HEADER_ROW = 5;
    private const FIRST_ROW = 6;
    private const KEY_COL = 8;
    private const HEADERS = [
        'თარიღი', 'შეკვეთის ნომერი', 'ნივთი', 'კლიენტი', 'სტატუსი',
        'გაუქმებული თანხა', 'დაბრუნებული თანხა', 'მიზეზი / შენიშვნა', 'პოზიციის ID',
    ];

    private array $sheets = [];
    private array $requests = [];
    private array $warnings = [];
    private array $stats = [];

    public static function isArchiveTitle(string $title): bool
    {
        return $title === self::ARCHIVE_TITLE;
    }

    /** Only the visible active list is a managed source identity, not history. */
    public function knownLineKeys(array $workbook): array
    {
        $this->sheets = $workbook['sheets'] ?? [];
        $this->validateSheet(self::SHEET_ID, self::TITLE);
        return array_keys($this->index());
    }

    /** @return array{requests:array,stats:array,warnings:array,expected_active_keys:list<string>} */
    public function plan(array $workbook, array $snapshot): array
    {
        $this->sheets = $workbook['sheets'] ?? [];
        $this->requests = $this->warnings = [];
        $this->stats = array_fill_keys(['cancellations_inserted', 'cancellations_adopted', 'cancellations_updated', 'cancellations_removed', 'cancellations_archived', 'cancellations_reordered', 'cancellations_preserved_missing'], 0);
        $this->validateSheet(self::SHEET_ID, self::TITLE);
        if (! is_array($snapshot['lines'] ?? null) || ! is_array($snapshot['confirmed_deleted_keys'] ?? null)) {
            throw new RuntimeException('Incomplete cancellation snapshot; no changes planned.');
        }

        $lines = [];
        $wanted = [];
        foreach ($snapshot['lines'] as $line) {
            $key = $line['key'] ?? null;
            if (! $this->isKey($key) || ! is_string($line['status'] ?? null) || ! is_bool($line['active'] ?? null) || isset($lines[$key])) {
                throw new RuntimeException('Invalid or duplicate cancellation source identity.');
            }
            $lines[$key] = $line;
            if ($line['active'] && $line['status'] === 'cancelled') {
                $this->sourceValues($line); // Validate before building any plan.
                $wanted[$key] = $line;
            }
        }
        $deleted = [];
        foreach ($snapshot['confirmed_deleted_keys'] as $key) {
            if (! $this->isKey($key) || isset($lines[$key])) {
                throw new RuntimeException('Contradictory cancellation deletion evidence.');
            }
            $deleted[$key] = true;
        }

        // The sheet's unmanaged historical/manual rows are never deleted. Only
        // managed stable identities with a positive status/deletion observation
        // may leave the active cancellation list.
        $old = $this->index();
        arsort($old, SORT_NUMERIC);
        foreach ($old as $key => $row) {
            if (isset($wanted[$key])) {
                continue;
            }
            if (! isset($deleted[$key]) && ! isset($lines[$key])) {
                $this->stats['cancellations_preserved_missing']++;
                continue; // Absence from a partial/date-limited source is not restoration/deletion.
            }
            if ($this->hasManualData($row)) {
                $archive = $this->archiveSheet();
                $archiveRow = $this->insertAtEnd($archive);
                $this->moveCells(self::SHEET_ID, $row, $archive, $archiveRow, $this->width(self::SHEET_ID));
                $state = isset($deleted[$key]) ? 'წაშლილია (ისტორია)'
                    : (($lines[$key]['status'] === 'inactive' || ! $lines[$key]['active']) ? 'ამოღებულია (ისტორია)' : 'აღდგენილია (ისტორია)');
                $this->writeValues($archive, $archiveRow, [4 => $this->text($state)]);
                $this->format($archive, $archiveRow, $archiveRow, 4, 5, ['backgroundColor' => $this->rgb(225, 230, 237), 'textFormat' => ['bold' => true, 'foregroundColor' => $this->rgb(45, 54, 66)]]);
                $this->stats['cancellations_archived']++;
            }
            $this->removeRow(self::SHEET_ID, $row);
            $this->stats['cancellations_removed']++;
        }
        if ($this->stats['cancellations_preserved_missing'] > 0) {
            $this->warnings[] = 'Cancellation positions with no authoritative source update were retained unchanged.';
        }

        // Deterministically handle known keys, adopt uniquely matching historic
        // unkeyed entries when possible, and never manufacture a duplicate.
        $pairCounts = [];
        foreach ($wanted as $line) {
            $pair = $this->pair($line['order_number'], $line['product_name']);
            $pairCounts[$pair] = ($pairCounts[$pair] ?? 0) + 1;
        }
        uasort($wanted, fn (array $a, array $b): int => [$a['date'], $a['order_number'], $a['key']] <=> [$b['date'], $b['order_number'], $b['key']]);
        foreach ($wanted as $key => $line) {
            $rows = $this->index();
            $row = $rows[$key] ?? null;
            $new = false;
            if ($row === null) {
                $pair = $this->pair($line['order_number'], $line['product_name']);
                $row = $this->adoptableRow($line, $pairCounts[$pair]);
                if ($row !== null) {
                    $this->stats['cancellations_adopted']++;
                } else {
                    $row = $this->insertAtEnd(self::SHEET_ID);
                    $new = true;
                    $this->stats['cancellations_inserted']++;
                }
            }
            $changed = $this->writeValues(self::SHEET_ID, $row, $this->sourceValues($line));
            if (! $new && isset($rows[$key]) && $changed) {
                $this->stats['cancellations_updated']++;
            }
            if ($new || ! isset($rows[$key])) {
                $this->styleCancelledRow($row);
            }
        }

        // Move only managed rows into their date order. Unmanaged rows may shift
        // position as a consequence of row moves but retain their contents, notes,
        // formatting and relative order. No values-only reconstruction is used.
        $this->sortManaged();
        $this->hideKeyColumn(self::SHEET_ID);
        $expected = array_keys($this->index());
        sort($expected, SORT_STRING);
        return ['requests' => $this->requests, 'stats' => $this->stats, 'warnings' => $this->warnings, 'expected_active_keys' => $expected];
    }

    private function validateSheet(int $id, string $title): void
    {
        $sheet = $this->sheets[$id] ?? null;
        if (! is_array($sheet) || ($sheet['properties']['title'] ?? null) !== $title
            || (int) ($sheet['properties']['sheetId'] ?? -1) !== $id
            || $this->width($id) < count(self::HEADERS) || $this->height($id) < self::FIRST_ROW) {
            throw new RuntimeException('Cancellation worksheet is missing or its layout changed; review before synchronization.');
        }
        foreach (self::HEADERS as $col => $header) {
            if (($sheet['rows'][self::HEADER_ROW][$col]['stringValue'] ?? null) !== $header) {
                throw new RuntimeException('Cancellation worksheet headers changed; review before synchronization.');
            }
        }
    }

    /** @return array<string,int> */
    private function index(): array
    {
        $rows = [];
        foreach ($this->sheets[self::SHEET_ID]['rows'] ?? [] as $row => $cells) {
            if ($row < self::FIRST_ROW) {
                continue;
            }
            $key = $cells[self::KEY_COL]['stringValue'] ?? null;
            if (! $this->isKey($key)) {
                continue; // An unrelated preexisting row belongs to the user.
            }
            if (isset($rows[$key])) {
                throw new RuntimeException('Duplicate cancellation position in workbook; resolve before synchronization.');
            }
            $rows[$key] = (int) $row;
        }
        return $rows;
    }

    private function isKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^delivery:[1-9][0-9]{0,18}:line:[1-9][0-9]{0,18}$/D', $key) === 1;
    }

    private function sourceValues(array $line): array
    {
        foreach (['order_number', 'product_name', 'customer_name', 'date', 'key'] as $field) {
            if (! is_string($line[$field] ?? null)) {
                throw new RuntimeException('Cancelled position is missing required source details.');
            }
        }
        $quantity = $line['qty'] ?? null;
        $cents = $line['unit_sale_cents'] ?? null;
        if (! is_int($quantity) || $quantity < 1 || ! is_int($cents) || $cents < 0 || $cents > intdiv(PHP_INT_MAX, $quantity)) {
            throw new RuntimeException('Cancelled position has invalid quantity or original sale amount.');
        }
        // Original operator-entered product price, not shipping and not bank-fee
        // markup. G/H are entirely manual; no guessed refund or reason.
        return [0 => $this->number($this->serial($line['date'])), 1 => $this->text($line['order_number']),
            2 => $this->text($line['product_name']), 3 => $this->text($line['customer_name']),
            4 => $this->text('გაუქმებულია'), 5 => $this->number(($cents * $quantity) / 100),
            self::KEY_COL => $this->text($line['key'])];
    }

    private function pair(string $number, string $product): string
    {
        return json_encode([trim($number), trim($product)], JSON_THROW_ON_ERROR);
    }

    private function adoptableRow(array $line, int $matchingSourceCount): ?int
    {
        $matches = [];
        $pair = $this->pair($line['order_number'], $line['product_name']);
        if (trim($line['order_number']) === '' || trim($line['product_name']) === '') {
            return null;
        }
        foreach ($this->sheets[self::SHEET_ID]['rows'] ?? [] as $row => $cells) {
            if ($row < self::FIRST_ROW || $this->isKey($cells[self::KEY_COL]['stringValue'] ?? null)) {
                continue;
            }
            if ($this->pair($cells[1]['stringValue'] ?? '', $cells[2]['stringValue'] ?? '') !== $pair) {
                continue;
            }
            $customer = trim((string) ($cells[3]['stringValue'] ?? ''));
            if (($customer !== '' && $customer !== trim($line['customer_name']))
                || (isset($cells[self::KEY_COL]) && $cells[self::KEY_COL] !== ['stringValue' => ''])) {
                throw new RuntimeException('An unkeyed cancellation may duplicate a source position; review before synchronization.');
            }
            $matches[] = (int) $row;
        }
        if ($matches === []) {
            return null;
        }
        if (count($matches) !== 1 || $matchingSourceCount !== 1) {
            throw new RuntimeException('An unkeyed cancellation is ambiguous; review before synchronization to avoid duplication.');
        }
        return $matches[0];
    }

    private function hasManualData(int $row): bool
    {
        $cells = $this->sheets[self::SHEET_ID]['rows'][$row] ?? [];
        if (isset($cells[6]) || isset($cells[7]) || ! empty($this->sheets[self::SHEET_ID]['notes'][$row])) {
            return true;
        }
        foreach (array_keys($cells) as $col) {
            if ($col > self::KEY_COL) {
                return true;
            }
        }
        return false;
    }

    private function archiveSheet(): int
    {
        foreach ($this->sheets as $id => $sheet) {
            if (($sheet['properties']['title'] ?? null) !== self::ARCHIVE_TITLE) {
                continue;
            }
            $id = (int) $id;
            $this->validateSheet($id, self::ARCHIVE_TITLE);
            if ($this->width($id) < $this->width(self::SHEET_ID)) {
                $length = $this->width(self::SHEET_ID) - $this->width($id);
                $this->requests[] = ['appendDimension' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'length' => $length]];
                $this->sheets[$id]['properties']['gridProperties']['columnCount'] += $length;
            }
            return $id;
        }

        // Main monthly-sheet IDs are <2e9. Use a high independent ID so two
        // planners that add sheets in the same batch cannot collide.
        $id = 2031010459;
        while (isset($this->sheets[$id]) && $id < 2147483647) {
            ++$id;
        }
        if (isset($this->sheets[$id])) {
            throw new RuntimeException('Cancellation archive sheet ID is unavailable.');
        }
        $props = ['sheetId' => $id, 'title' => self::ARCHIVE_TITLE, 'hidden' => true,
            'gridProperties' => ['rowCount' => 1000, 'columnCount' => $this->width(self::SHEET_ID), 'frozenRowCount' => self::HEADER_ROW]];
        $this->sheets[$id] = ['properties' => $props, 'rows' => [], 'notes' => [], 'hiddenColumns' => []];
        $this->requests[] = ['addSheet' => ['properties' => $props]];
        $this->writeValues($id, 2, [0 => $this->text(self::ARCHIVE_TITLE)]);
        $this->writeValues($id, 3, [0 => $this->text('აღდგენილი / წაშლილი პოზიციების ხელით შეტანილი დაბრუნებები და შენიშვნები; აქტიურ სიაში არ ითვლება.')]);
        $this->writeValues($id, self::HEADER_ROW, array_map(fn (string $v): array => $this->text($v), self::HEADERS));
        $this->format($id, self::HEADER_ROW, self::HEADER_ROW, 0, count(self::HEADERS), ['backgroundColor' => $this->rgb(37, 51, 66),
            'textFormat' => ['bold' => true, 'foregroundColor' => $this->rgb(255, 255, 255)], 'wrapStrategy' => 'WRAP']);
        $this->hideKeyColumn($id);
        return $id;
    }

    private function insertAtEnd(int $id): int
    {
        $last = self::HEADER_ROW;
        foreach (['rows', 'notes'] as $field) {
            foreach ($this->sheets[$id][$field] ?? [] as $row => $cells) {
                if ($cells !== []) {
                    $last = max($last, (int) $row);
                }
            }
        }
        $row = $last + 1;
        if ($row > $this->height($id)) {
            $this->requests[] = ['appendDimension' => ['sheetId' => $id, 'dimension' => 'ROWS', 'length' => 1]];
        } else {
            // Insert rather than overwrite an apparently blank row a user may
            // have begun editing while the snapshot was loading.
            $this->requests[] = ['insertDimension' => ['range' => ['sheetId' => $id, 'dimension' => 'ROWS', 'startIndex' => $row - 1, 'endIndex' => $row], 'inheritFromBefore' => true]];
        }
        $this->sheets[$id]['properties']['gridProperties']['rowCount']++;
        return $row;
    }

    private function moveCells(int $from, int $sourceRow, int $to, int $targetRow, int $width): void
    {
        $this->requests[] = ['cutPaste' => ['source' => $this->grid($from, $sourceRow, $sourceRow, 0, $width),
            'destination' => ['sheetId' => $to, 'rowIndex' => $targetRow - 1, 'columnIndex' => 0], 'pasteType' => 'PASTE_NORMAL']];
        foreach (['rows', 'notes'] as $field) {
            $this->sheets[$to][$field][$targetRow] = $this->sheets[$from][$field][$sourceRow] ?? [];
            unset($this->sheets[$from][$field][$sourceRow]);
        }
    }

    private function removeRow(int $id, int $row): void
    {
        $this->requests[] = ['deleteDimension' => ['range' => ['sheetId' => $id, 'dimension' => 'ROWS', 'startIndex' => $row - 1, 'endIndex' => $row]]];
        foreach (['rows', 'notes'] as $field) {
            $shifted = [];
            foreach ($this->sheets[$id][$field] ?? [] as $r => $cells) {
                if ($r !== $row) {
                    $shifted[$r > $row ? $r - 1 : $r] = $cells;
                }
            }
            $this->sheets[$id][$field] = $shifted;
        }
        $this->sheets[$id]['properties']['gridProperties']['rowCount']--;
    }

    private function sortManaged(): void
    {
        $id = self::SHEET_ID;
        $index = $this->index();
        $desired = array_keys($index);
        usort($desired, function (string $a, string $b) use ($index, $id): int {
            $x = $this->sheets[$id]['rows'][$index[$a]];
            $y = $this->sheets[$id]['rows'][$index[$b]];
            return [$this->sortDate($x[0] ?? []), $x[1]['stringValue'] ?? '', $a] <=> [$this->sortDate($y[0] ?? []), $y[1]['stringValue'] ?? '', $b];
        });
        foreach ($desired as $offset => $key) {
            $index = $this->index();
            $slots = array_values($index);
            sort($slots, SORT_NUMERIC);
            $target = $slots[$offset];
            $source = $index[$key];
            if ($source === $target) {
                continue;
            }
            if ($source < $target) {
                throw new RuntimeException('Unexpected cancellation row ordering; no changes planned.');
            }
            $this->requests[] = ['moveDimension' => ['source' => ['sheetId' => $id, 'dimension' => 'ROWS', 'startIndex' => $source - 1, 'endIndex' => $source],
                'destinationIndex' => $target - 1]];
            foreach (['rows', 'notes'] as $field) {
                $shifted = [];
                foreach ($this->sheets[$id][$field] ?? [] as $r => $cells) {
                    $destination = $r === $source ? $target : ($r >= $target && $r < $source ? $r + 1 : $r);
                    $shifted[$destination] = $cells;
                }
                $this->sheets[$id][$field] = $shifted;
            }
            $this->stats['cancellations_reordered']++;
        }
    }

    private function sortDate(array $cell): int|float
    {
        if (is_numeric($cell['numberValue'] ?? null)) {
            return (float) $cell['numberValue'];
        }
        $value = $cell['stringValue'] ?? '';
        foreach (['Y-m-d', 'd.m.Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($date !== false && $date->format($format) === $value) {
                return $this->serial($date->format('Y-m-d'));
            }
        }
        return PHP_INT_MAX; // An unverified legacy date remains retained, at end.
    }

    /** Writes only the explicitly supplied columns; notes/formats are untouched. */
    private function writeValues(int $id, int $row, array $values): bool
    {
        $changed = false;
        foreach ($values as $col => $value) {
            $old = $this->sheets[$id]['rows'][$row][$col] ?? null;
            if ($old === $value || (isset($old['numberValue'], $value['numberValue']) && (float) $old['numberValue'] === (float) $value['numberValue'])) {
                continue;
            }
            $this->requests[] = ['updateCells' => ['range' => $this->grid($id, $row, $row, (int) $col, (int) $col + 1),
                'rows' => [['values' => [['userEnteredValue' => $value]]]], 'fields' => 'userEnteredValue']];
            $this->sheets[$id]['rows'][$row][$col] = $value;
            $changed = true;
        }
        return $changed;
    }

    private function styleCancelledRow(int $row): void
    {
        $id = self::SHEET_ID;
        $this->format($id, $row, $row, 0, 8, ['backgroundColor' => $this->rgb(248, 215, 219), 'verticalAlignment' => 'MIDDLE', 'wrapStrategy' => 'WRAP']);
        $this->format($id, $row, $row, 4, 5, ['backgroundColor' => $this->rgb(185, 28, 28), 'textFormat' => ['bold' => true, 'foregroundColor' => $this->rgb(255, 255, 255)]]);
        $this->format($id, $row, $row, 0, 1, ['numberFormat' => ['type' => 'DATE', 'pattern' => 'dd.mm.yyyy']]);
        $this->format($id, $row, $row, 5, 7, ['numberFormat' => ['type' => 'NUMBER', 'pattern' => '#,##0.00 "₾";[Red]-#,##0.00 "₾";0.00 "₾"']]);
        $this->requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'ROWS', 'startIndex' => $row - 1, 'endIndex' => $row], 'properties' => ['pixelSize' => 42], 'fields' => 'pixelSize']];
    }

    private function hideKeyColumn(int $id): void
    {
        if (($this->sheets[$id]['hiddenColumns'][self::KEY_COL] ?? false) === true) {
            return;
        }
        $this->requests[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $id, 'dimension' => 'COLUMNS', 'startIndex' => self::KEY_COL, 'endIndex' => self::KEY_COL + 1],
            'properties' => ['hiddenByUser' => true], 'fields' => 'hiddenByUser']];
        $this->sheets[$id]['hiddenColumns'][self::KEY_COL] = true;
    }

    private function format(int $id, int $r1, int $r2, int $c1, int $c2, array $format): void
    {
        $mask = implode(',', array_map(fn (string $field): string => 'userEnteredFormat.'.$field, array_keys($format)));
        $this->requests[] = ['repeatCell' => ['range' => $this->grid($id, $r1, $r2, $c1, $c2), 'cell' => ['userEnteredFormat' => $format], 'fields' => $mask]];
    }

    private function grid(int $id, int $r1, int $r2, int $c1, int $c2): array
    {
        return ['sheetId' => $id, 'startRowIndex' => $r1 - 1, 'endRowIndex' => $r2, 'startColumnIndex' => $c1, 'endColumnIndex' => $c2];
    }

    private function width(int $id): int { return (int) ($this->sheets[$id]['properties']['gridProperties']['columnCount'] ?? 0); }
    private function height(int $id): int { return (int) ($this->sheets[$id]['properties']['gridProperties']['rowCount'] ?? 0); }
    private function text(string $value): array { return ['stringValue' => $value]; }
    private function number(int|float $value): array { return ['numberValue' => $value]; }
    private function rgb(int $r, int $g, int $b): array { return ['red' => $r / 255, 'green' => $g / 255, 'blue' => $b / 255]; }

    private function serial(string $date): int
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new RuntimeException('Invalid cancellation delivery date.');
        }
        return (int) (new DateTimeImmutable('1899-12-30'))->diff($parsed)->format('%r%a');
    }
}
