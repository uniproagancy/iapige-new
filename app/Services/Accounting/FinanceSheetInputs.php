<?php

namespace App\Services\Accounting;

use App\Services\AccountingSheets\GoogleSheetsClient;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

/** Reads the manually entered expense inputs from the existing private finance workbook. */
final class FinanceSheetInputs
{
    private const WORKBOOK = '1WFy1bkWy-0FKnYxNFjvmdrs1OBibQwTiYf4GezJUFdQ';
    private const CREDENTIALS = '/home/unipro/iapi-finance-sync/credentials.json';
    private const FIRST_DAY = '2026-11-30';
    private const LEGACY_SHEET = 30112026;
    private const DAY_TOTAL = 'დღის ჯამი';
    private const BANK_REVIEW_HEADER = 'შემოწმების სტატუსი';
    private const PURCHASE_UNIT_HEADER = 'შესყიდვის ფასი';
    private const PURCHASE_LINE_HEADER = 'შესყიდვის ჯამი';
    private const MONTHS = [1 => 'იანვარი', 'თებერვალი', 'მარტი', 'აპრილი', 'მაისი', 'ივნისი', 'ივლისი', 'აგვისტო', 'სექტემბერი', 'ოქტომბერი', 'ნოემბერი', 'დეკემბერი'];
    private const DAY_FIELDS = [5 => 'other', 9 => 'fuel', 10 => 'boost'];
    private const LEGACY_DAY_FIELDS = ['სხვა დამატებითი ხარჯი' => 'other', 'საწვავი / მძღოლი' => 'fuel', 'რეკლამა / ბუსტი' => 'boost'];

    /**
     * Amounts are GEL. Item amounts retain their entered value and the layout
     * identifies whether they were entered as unit costs or full line totals.
     * Only explicitly entered numeric costs are returned.
     *
     * @return array{available:bool,items:array<int,float>,item_cost_is_unit:array<int,bool>,deliveries:array<int,array<string,float>>,days:array<string,array<string,float>>}
     */
    public function read(string $from, string $to): array
    {
        $inputs = ['available' => true, 'items' => [], 'item_cost_is_unit' => [], 'deliveries' => [], 'days' => []];
        if ($to < self::FIRST_DAY) {
            return $inputs;
        }

        $client = new GoogleSheetsClient(self::WORKBOOK, (string) config('services.iapi_finance_sheets.credentials_path', self::CREDENTIALS), readOnly: true);
        try {
            return $this->readInputs($client, max($from, self::FIRST_DAY), $to, $inputs);
        } catch (ConnectionException|RuntimeException) {
            // In an export, a blocked connection must never be mistaken for a workbook with no costs.
            $inputs['available'] = false;

            return $inputs;
        }
    }

    private function readInputs(GoogleSheetsClient $client, string $from, string $to, array $inputs): array
    {
        $monthTitles = $this->monthTitles($from, $to);
        $targetSheets = [];
        foreach ($client->sheetProperties() as $sheet) {
            $id = (int) $sheet['sheetId'];
            $title = $sheet['title'];
            $legacy = $id === self::LEGACY_SHEET || $title === '30.11.2026';
            if ($legacy ? $from > self::FIRST_DAY : ! isset($monthTitles[$title])) {
                continue;
            }

            $last = (int) ($sheet['gridProperties']['rowCount'] ?? 0);
            $columns = (int) ($sheet['gridProperties']['columnCount'] ?? 0);
            if ($last < 7 || $last > 50000 || $columns < 25) {
                throw new RuntimeException('The private financial sheet has an unsupported grid.');
            }
            $targetSheets[$id] = ['title' => $title, 'last' => $last, 'columns' => $columns, 'legacy' => $legacy];
        }

        foreach (array_chunk($targetSheets, 4, true) as $chunk) {
            $ranges = [];
            foreach ($chunk as $sheet) {
                $title = "'".str_replace("'", "''", $sheet['title'])."'!";
                // Read G6 and both possible input layouts in one request. A concurrent column
                // insertion cannot occur between deciding the layout and reading the expenses.
                foreach (['A:A', 'F:H', 'I:L', 'S:U', $sheet['columns'] > 25 ? 'Y:Z' : 'Y:Y'] as $columns) {
                    [$start, $end] = explode(':', $columns, 2);
                    $ranges[] = $title.$start.'6:'.$end.$sheet['last'];
                }
                if ($sheet['legacy']) {
                    $ranges[] = $title.'D7:D'.$sheet['last'];
                }
            }

            $entered = $client->readEnteredRanges($ranges);
            foreach ($chunk as $id => $sheet) {
                $this->extract($inputs, $entered[$id] ?? [], $sheet['legacy'], $from, $to);
            }
        }

        return $inputs;
    }

    /** @return array<string,true> */
    private function monthTitles(string $from, string $to): array
    {
        $titles = [];
        $limit = new DateTimeImmutable($to);
        $month = new DateTimeImmutable(substr($from, 0, 7).'-01');
        while ($month <= $limit) {
            $titles[self::MONTHS[(int) $month->format('n')].' '.$month->format('Y')] = true;
            $month = $month->modify('first day of next month');
        }

        return $titles;
    }

    private function extract(array &$inputs, array $rows, bool $legacy, string $from, string $to): void
    {
        $offset = (int) (($rows[6][6]['stringValue'] ?? null) === self::BANK_REVIEW_HEADER);
        $purchaseHeader = $rows[6][6 + $offset]['stringValue'] ?? null;
        if (! in_array($purchaseHeader, [self::PURCHASE_UNIT_HEADER, self::PURCHASE_LINE_HEADER], true)
            || ($rows[6][8 + $offset]['stringValue'] ?? null) !== 'კურიერის ხარჯი'
            || ($rows[6][18 + $offset]['stringValue'] ?? null) !== 'პოზიციის ID') {
            throw new RuntimeException('The private financial sheet has an unexpected expense layout.');
        }

        $unitCosts = $purchaseHeader === self::PURCHASE_UNIT_HEADER;
        ksort($rows, SORT_NUMERIC);
        $legacyFooter = false;
        foreach ($rows as $rowNumber => $row) {
            if ($rowNumber <= 6) {
                continue;
            }
            $key = $row[18 + $offset]['stringValue'] ?? '';
            $label = $row[0]['stringValue'] ?? '';
            if (preg_match('/^delivery:([1-9][0-9]*):line:([1-9][0-9]*)$/D', $key, $parts)) {
                $date = $this->date($row[0] ?? []);
                if ($date && $date >= $from && $date <= $to) {
                    $this->orderCosts($inputs, $row, (int) $parts[1], (int) $parts[2], $offset, $unitCosts);
                }
                continue;
            }

            if ($legacy) {
                $legacyFooter = $legacyFooter || $label === self::DAY_TOTAL;
                $field = self::LEGACY_DAY_FIELDS[$label] ?? null;
                if ($legacyFooter && $field !== null && ($cost = $this->money($row[3] ?? [])) !== null) {
                    $this->storeExpense($inputs['days'][self::FIRST_DAY], $field, $cost);
                }
                continue;
            }

            if ($label === self::DAY_TOTAL) {
                $footer = $rows[$rowNumber + 1] ?? [];
                $date = $this->date($footer[0] ?? []);
                if ($date && $date >= $from && $date <= $to) {
                    foreach (self::DAY_FIELDS as $column => $field) {
                        $inputColumn = $column >= 6 ? $column + $offset : $column;
                        if (($cost = $this->money($footer[$inputColumn] ?? [])) !== null) {
                            $this->storeExpense($inputs['days'][$date], $field, $cost);
                        }
                    }
                }
            }
        }
    }

    private function orderCosts(array &$inputs, array $row, int $delivery, int $item, int $offset, bool $unitCosts): void
    {
        if (($cost = $this->money($row[6 + $offset] ?? [])) !== null) {
            if (isset($inputs['item_cost_is_unit'][$item]) && $inputs['item_cost_is_unit'][$item] !== $unitCosts) {
                throw new RuntimeException('Conflicting expense inputs were found in the private financial sheet.');
            }
            $this->storeExpense($inputs['items'], $item, $cost);
            $inputs['item_cost_is_unit'][$item] = $unitCosts;
        }
        foreach ([8 => 'courier', 24 => 'other'] as $column => $field) {
            $cell = $row[$column + $offset] ?? [];
            if (isset($cell['stringValue']) && (float) ($row[19 + $offset]['numberValue'] ?? 0) !== 1.0) {
                continue; // Secondary/unproven expense text cannot become an order-level charge.
            }
            if (($cost = $this->money($row[$column + $offset] ?? [])) !== null) {
                $this->storeExpense($inputs['deliveries'][$delivery], $field, $cost);
            }
        }
    }

    private function storeExpense(?array &$costs, int|string $key, float $cost): void
    {
        if (isset($costs[$key]) && $costs[$key] !== $cost) {
            throw new RuntimeException('Conflicting expense inputs were found in the private financial sheet.');
        }
        $costs[$key] = $cost;
    }

    private function money(array $cell): ?float
    {
        return CurrencyTextMoney::read($cell);
    }

    private function date(array $cell): ?string
    {
        $serial = $cell['numberValue'] ?? null;
        if (array_key_exists('formulaValue', $cell) || (! is_int($serial) && ! is_float($serial))
            || ! is_finite($serial) || $serial < 35000 || $serial > 100000 || floor((float) $serial) !== (float) $serial) {
            return null;
        }

        return (new DateTimeImmutable('1899-12-30'))->modify('+'.(int) $serial.' days')->format('Y-m-d');
    }
}
