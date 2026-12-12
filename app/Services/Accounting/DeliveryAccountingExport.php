<?php

namespace App\Services\Accounting;

use App\Models\User;
use App\Services\AccountingSheets\MonthlyOrderBankReview;
use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Conditional;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DeliveryAccountingExport
{
    private const INSTALLMENT_PERCENT = ['credo_installment' => 10, 'bog_installment' => 5, 'tbc_installment' => 5];
    private const MONEY_FORMAT = '#,##0.00 "₾";[Red]-#,##0.00 "₾";0.00 "₾"';
    private const NAVY = 'FF253342';
    private const TEAL = 'FF245B63';
    private const TOTAL = 'FFDCEFF0';
    private const MANUAL = 'FFFFF0D2';
    private const FORMULA = 'FFE6F0FF';
    private const PROFIT = 'FFCDECD5';

    public function download(string $from, string $to, User $actor): StreamedResponse
    {
        $data = app(DeliveryAccounting::class)->dataForExport($from, $to, $actor);

        return response()->streamDownload(function () use ($data) {
            $book = $this->spreadsheet($data);
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, 'iapi-accounting-'.$from.'_'.$to.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function spreadsheet(array $data): Spreadsheet
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('IAPI.GE')->setTitle(__('accounting.title'));
        $book->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $sheet = $book->getActiveSheet()->setTitle(__('accounting.sheets.orders'));
        $this->prepareOrdersSheet($sheet, $data);

        $withinPeriod = static fn (string $date): bool => $date >= $data['from'] && $date <= $data['to'];
        $days = array_filter($data['sheet_days'] ?? [], static fn (array $expenses, string $date): bool => $withinPeriod($date)
            && array_filter($expenses, 'is_numeric') !== [], ARRAY_FILTER_USE_BOTH);
        $orders = collect($data['orders'])
            ->filter(fn (array $order) => $withinPeriod($order['delivery_date'])
                && in_array($order['status'], ['active', 'picked_up', 'delivered'], true));
        $ordersByDay = $orders->groupBy('delivery_date');
        $includedDeliveries = $orders->keyBy('delivery_id');
        $bankByDelivery = collect($data['bank_rows'] ?? [])->filter(static fn (array $entry): bool => isset($entry['delivery_id']))->keyBy('delivery_id');
        $excludedByDay = $bankByDelivery->filter(static fn (array $entry): bool => ! $includedDeliveries->has($entry['delivery_id'])
            && $withinPeriod($entry['date']) && in_array($entry['delivery_status'] ?? '', ['held', 'cancelled'], true))->groupBy('date');
        $dates = array_unique(array_merge($ordersByDay->keys()->all(), $excludedByDay->keys()->all(), array_keys($days)));
        sort($dates, SORT_STRING);
        $reviewBlocks = [];
        $dailyTotals = [];

        $row = 7;
        foreach ($dates as $date) {
            $this->banner($sheet, $row++, 'R', __('accounting.export.day_title', ['date' => (new DateTimeImmutable($date))->format('d.m.Y')]));
            $start = $row;
            foreach ($ordersByDay->get($date, collect()) as $order) {
                $lines = collect($order['lines'])->values();
                if ($lines->isEmpty()) {
                    $subtotal = $order['product_revenue_cents'];
                    $lines->push(['name' => __('accounting.export.item_missing'), 'qty' => $subtotal > 0 ? 1 : 0, 'unit_sale_cents' => $subtotal, 'supplier_name' => $order['supplier_group']]);
                }

                $first = $row;
                foreach ($lines as $line) {
                    $this->writeLine($book, $sheet, $order, $line, $row, $row === $first);
                    $row++;
                }
                $this->writeOrderReferences($book, $sheet, (string) $order['delivery_id'], $first, $row - 1);
                $reviewBlocks[] = [$first, $row - 1, $bankByDelivery->get($order['delivery_id'], []) + [
                    'payment_code' => $order['payment'] ?? null,
                    'payment_label' => $order['payment_label'] ?? null,
                    'delivery_status' => $order['status'],
                ]];
            }
            foreach ($excludedByDay->get($date, []) as $entry) {
                $this->writeExcludedDelivery($sheet, $row, $entry);
                $reviewBlocks[] = [$row, $row, $entry];
                $row++;
            }
            $this->writeDayTotals($book, $sheet, $date, $days[$date] ?? [], $row, $start);
            $dailyTotals[] = $row + 1;
            $row += 3;
        }

        if ($dates === []) {
            $this->mergedText($sheet, 'A7:R7', __('accounting.no_orders'));
            $sheet->getRowDimension(7)->setRowHeight(26);
            $row = 9;
        }
        $this->writePeriodTotals($book, $sheet, $row);
        $sheet->getStyle('A1:R'.($row + 1))->getAlignment()->setVertical('center');
        $sheet->getPageSetup()->setPrintArea('A1:R'.($row + 1));
        $this->addOrderBankReviews($sheet, $reviewBlocks, $dailyTotals, $row - 1);
        $this->writePayrollSheet($book, $data);
        $this->writeBankReviewSheet($book, $data);
        $book->setActiveSheetIndex(0);

        return $book;
    }

    private function prepareOrdersSheet(Worksheet $sheet, array $data): void
    {
        foreach (['A' => 13, 'B' => 18, 'C' => 16, 'D' => 28, 'E' => 8, 'F' => 21, 'G' => 15, 'H' => 14, 'I' => 13, 'J' => 25, 'K' => 16, 'L' => 19, 'M' => 15, 'N' => 15, 'O' => 15, 'P' => 12, 'Q' => 16, 'R' => 21] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        foreach (['S','T','U','V','W','X','Y','Z','AA','AB','AC','AD','AE'] as $column) {
            $sheet->getColumnDimension($column)->setVisible(false);
        }
        $sheet->setShowGridlines(false);
        $sheet->freezePane('A7');
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A3)->setFitToWidth(1)->setFitToHeight(0);
        $this->banner($sheet, 2, 'R', 'IAPI.GE | '.__('accounting.title'));
        $this->mergedText($sheet, 'A3:R3', $data['from'].' — '.$data['to'].'   ·   '.__('accounting.export.xlsx_help'));
        $sheet->getStyle('A3:R3')->getAlignment()->setWrapText(true);
        $sheet->getRowDimension(3)->setRowHeight(32);
        if (! empty($data['sheet_input_warning'])) {
            $this->mergedText($sheet, 'A4:R4', $data['sheet_input_warning']);
            $this->fill($sheet, 'A4:R4', self::MANUAL);
            $sheet->getStyle('A4:R4')->getAlignment()->setWrapText(true);
            $sheet->getRowDimension(4)->setRowHeight(30);
        }
        $this->mergedText($sheet, 'A5:R5', __('accounting.bank.xlsx_local_note'));
        $sheet->getStyle('A5:R5')->getAlignment()->setWrapText(true);
        $sheet->getRowDimension(5)->setRowHeight(25);
        $this->headers($sheet, 6, [
            'A' => 'date', 'B' => 'customer', 'C' => 'phone', 'D' => 'product', 'E' => 'quantity', 'F' => 'payment',
            'G' => 'purchase_total_short', 'H' => 'base_sale_total', 'I' => 'courier_short', 'J' => 'address', 'K' => 'status',
            'L' => 'operator', 'M' => 'realization', 'N' => 'full_cost_short', 'O' => 'profit_before_daily',
            'P' => 'commission', 'Q' => 'supplier', 'R' => 'order_number',
        ], 'R', self::NAVY);
    }

    private function writeLine(Spreadsheet $book, Worksheet $sheet, array $order, array $line, int $row, bool $first): void
    {
        $code = (string) ($order['payment_code'] ?? $order['payment'] ?? '');
        $address = trim((string) ($order['address'] ?? ''));
        $city = trim((string) ($order['city'] ?? ''));
        if ($city !== '' && mb_stripos($address, $city) === false) {
            $address = $address === '' ? $city : $city.', '.$address;
        }
        $delivered = $order['status'] === 'delivered';
        $pickedUp = $order['status'] === 'picked_up' || ! empty($order['picked_up']);
        $status = $delivered ? __('accounting.status_delivered') : ($pickedUp ? __('accounting.export.picked_up') : __('accounting.status_active'));
        $productSku = trim((string) ($line['sku'] ?? ''));
        $productText = (string) $line['name']."\n".__('delivery.sku').': '
            .($productSku !== '' ? $productSku : __('delivery.unassigned'));
        $this->date($sheet, 'A'.$row, $order['delivery_date']);
        foreach ([
            'B' => $order['customer_name'], 'C' => $order['phone'], 'D' => $productText,
            'F' => $order['payment_label'] ?? $code, 'J' => $address, 'K' => $status, 'L' => $order['operator_name'] ?? null,
            'Q' => $line['supplier_name'] ?? $order['supplier_group'], 'R' => $order['order_number'],
        ] as $col => $value) {
            $this->text($sheet, $col.$row, trim((string) $value) !== '' ? (string) $value : '—');
        }
        $qty = (int) $line['qty'];
        $sheet->setCellValueExplicit('E'.$row, $qty, DataType::TYPE_NUMERIC);
        $sheet->setCellValueExplicit('H'.$row, $line['unit_sale_cents'] * $qty / 100, DataType::TYPE_NUMERIC);
        $purchase = array_key_exists('purchase_line_cost', $line) ? $line['purchase_line_cost']
            : (isset($line['purchase_unit_cost']) ? round($line['purchase_unit_cost'] * $qty, 2) : null);
        $this->input($sheet, 'G'.$row, $purchase);
        if ($first) {
            $this->input($sheet, 'I'.$row, $order['courier_cost'] ?? null);
            $this->input($sheet, 'U'.$row, $order['order_other_cost'] ?? null);
        }
        $sheet->setCellValueExplicit('V'.$row, (self::INSTALLMENT_PERCENT[$code] ?? 0) / 100, DataType::TYPE_NUMERIC);
        $sheet->setCellValueExplicit('Y'.$row, $first ? 1 : 0, DataType::TYPE_NUMERIC);
        $this->formula($sheet, 'S'.$row, '=ROUND(H'.$row.',2)');
        $this->formula($sheet, 'T'.$row, '=IF(E'.$row.'=0,0,IF(AND(ISNUMBER(G'.$row.'),G'.$row.'>=0),ROUND(G'.$row.',2),""))');
        $this->formula($sheet, 'M'.$row, '=ROUND(S'.$row.'*(1+V'.$row.'),2)');
        $this->formula($sheet, 'P'.$row, '=ROUND(S'.$row.'*2%,2)');
        $this->formula($sheet, 'Z'.$row, '=IF(AND(ISNUMBER(T'.$row.'),'.self::validOptionalCost('I'.$row).','.self::validOptionalCost('U'.$row).'),0,1)');
        $this->formula($sheet, 'N'.$row, '=IF(Z'.$row.'=0,ROUND(SUM(T'.$row.',I'.$row.',U'.$row.',P'.$row.'),2),"")');
        $this->formula($sheet, 'O'.$row, '=IF(ISNUMBER(N'.$row.'),ROUND(M'.$row.'-N'.$row.',2),"")');
        // Cash due combines product-only expected cash on ready/picked-up rows
        // and the existing actual company cash (receipt less shipping) once a
        // handover completes. No courier fee or bank payment is added here.
        if ($code === 'cash' && ! $delivered) {
            $this->formula($sheet, 'W'.$row, '=S'.$row);
        } else {
            $cash = $first && $delivered && $code === 'cash'
                ? max(0, ($order['cash_received_cents'] ?? $order['total_cents']) - $order['shipping_cents']) : 0;
            $sheet->setCellValueExplicit('W'.$row, $cash / 100, DataType::TYPE_NUMERIC);
        }
        $this->formula($sheet, 'X'.$row, $delivered ? '=M'.$row : '=0');
        if (isset($line['item_id'])) {
            foreach (['UNIT_COST' => 'G', 'COST' => 'T', 'PROFIT' => 'O'] as $key => $column) {
                $this->name($book, $sheet, 'ITEM_'.$line['item_id'].'_'.$key, $column.$row);
            }
        }
        foreach (['G','H','I','M','N','O','P'] as $col) {
            $this->formatMoney($sheet, $col.$row);
        }
        $this->fill($sheet, 'H'.$row, self::FORMULA);
        $this->fill($sheet, 'M'.$row.':P'.$row, self::FORMULA);
        if ($delivered || $pickedUp) {
            $this->fill($sheet, 'K'.$row, $delivered ? self::PROFIT : self::FORMULA);
        }
        $sheet->getStyle('A'.$row.':R'.$row)->getAlignment()->setWrapText(true);
        $sheet->getStyle('A'.$row.':R'.$row)->getBorders()->getBottom()->setBorderStyle(Border::BORDER_HAIR)->getColor()->setARGB('FFDCE3EB');
        $productLines = array_sum(array_map(static fn (string $part): int => max(1, (int) ceil(mb_strlen($part) / 28)), explode("\n", $productText)));
        $sheet->getRowDimension($row)->setRowHeight(max(39, min(104, 13 * max(3, (int) ceil(mb_strlen($address) / 26), $productLines))));
    }

    private function writeOrderReferences(Spreadsheet $book, Worksheet $sheet, string $id, int $first, int $last): void
    {
        $this->formula($sheet, 'AC'.$first, '=SUM(M'.$first.':M'.$last.')');
        $this->formula($sheet, 'AD'.$first, '=IF(COUNT(T'.$first.':T'.$last.')='.($last - $first + 1).',SUM(T'.$first.':T'.$last.'),"")');
        $this->formula($sheet, 'AE'.$first, '=IF(COUNT(O'.$first.':O'.$last.')='.($last - $first + 1).',SUM(O'.$first.':O'.$last.'),"")');
        foreach (['SALE' => 'AC', 'COST' => 'AD', 'COURIER' => 'I', 'PROFIT' => 'AE'] as $key => $column) {
            $this->name($book, $sheet, 'ORDER_'.$id.'_'.$key, $column.$first);
        }
    }

    private function writeExcludedDelivery(Worksheet $sheet, int $row, array $entry): void
    {
        $held = $entry['delivery_status'] === 'held';
        $this->date($sheet, 'A'.$row, $entry['date']);
        foreach (['B' => $entry['customer_name'], 'F' => $entry['payment_label'] ?? '—',
            'K' => __($held ? 'accounting.status_held' : 'accounting.status_cancelled'),
            'L' => $entry['operator_name'] ?? '—', 'R' => $entry['order_number']] as $col => $value) {
            $this->text($sheet, $col.$row, (string) $value);
        }
        // These rows are present for status review. They have no order values,
        // flags or formulas that could contribute to any financial subtotal.
        $range = 'A'.$row.':R'.$row;
        $this->fill($sheet, $range, $held ? 'FFE4D0FA' : 'FFF8D7DA');
        $sheet->getStyle($range)->getAlignment()->setWrapText(true);
        $sheet->getStyle('K'.$row)->getFont()->setBold(true);
        $sheet->getRowDimension($row)->setRowHeight(28);
    }

    private function writeDayTotals(Spreadsheet $book, Worksheet $sheet, string $date, array $expense, int $row, int $start): void
    {
        $this->totalsHeader($sheet, $row, 'day_totals');
        $row++;
        $this->styleTotals($sheet, $row);
        $this->date($sheet, 'A'.$row, $date);
        $last = $row - 2;
        foreach (['B' => 'Y', 'C' => 'W', 'D' => 'X', 'E' => 'E', 'G' => 'T', 'H' => 'S', 'M' => 'M', 'P' => 'P', 'Q' => 'Z'] as $target => $source) {
            $this->formula($sheet, $target.$row, $start <= $last ? '=SUM('.$source.$start.':'.$source.$last.')' : '=0');
        }
        foreach (['I' => 'I', 'L' => 'U'] as $target => $source) {
            $this->formula($sheet, $target.$row, $start <= $last ? '=SUMIF('.$source.$start.':'.$source.$last.',">=0")' : '=0');
        }
        foreach (['F' => 'other', 'J' => 'fuel', 'K' => 'boost'] as $col => $key) {
            $this->input($sheet, $col.$row, $expense[$key] ?? null);
        }
        $this->formula($sheet, 'AA'.$row, '=IF(AND('.self::validOptionalCost('F'.$row).','.self::validOptionalCost('J'.$row).','.self::validOptionalCost('K'.$row).'),ROUND(SUM(F'.$row.',I'.$row.',J'.$row.':L'.$row.',P'.$row.'),2),"")');
        $this->formula($sheet, 'N'.$row, '=IF(ISNUMBER(AA'.$row.'),ROUND(SUM(G'.$row.',AA'.$row.'),2),"")');
        $this->formula($sheet, 'O'.$row, '=IF(ISNUMBER(N'.$row.'),ROUND(M'.$row.'-N'.$row.',2),"")');
        $sheet->setCellValueExplicit('AB'.$row, 1, DataType::TYPE_NUMERIC);
        $key = str_replace('-', '', $date);
        foreach ($this->totalsNames() as $suffix => $col) {
            $this->name($book, $sheet, 'DAY_'.$key.'_'.$suffix, $col.$row);
        }
    }

    private function writePeriodTotals(Spreadsheet $book, Worksheet $sheet, int $row): void
    {
        $this->totalsHeader($sheet, $row, 'period_total');
        $this->styleTotals($sheet, $row + 1);
        $this->text($sheet, 'A'.($row + 1), __('accounting.export.total_short'));
        $last = $row - 1;
        $markers = '$AB$7:$AB$'.$last;
        $total = $row + 1;
        foreach (['B','C','D','E','F','G','H','I','J','K','L','M','P','Q'] as $col) {
            $this->formula($sheet, $col.$total, '=SUMIF('.$markers.',1,'.$col.'7:'.$col.$last.')');
        }
        $expenses = 'AA7:AA'.$last;
        $this->formula($sheet, 'AA'.$total, '=IF(COUNT('.$expenses.')=SUM('.$markers.'),ROUND(SUM('.$expenses.'),2),"")');
        $this->formula($sheet, 'N'.$total, '=IF(ISNUMBER(AA'.$total.'),ROUND(SUM(G'.$total.',AA'.$total.'),2),"")');
        $this->formula($sheet, 'O'.$total, '=IF(ISNUMBER(N'.$total.'),ROUND(M'.$total.'-N'.$total.',2),"")');
        foreach ($this->totalsNames() as $suffix => $col) {
            $this->name($book, $sheet, 'PERIOD_'.$suffix, $col.$total);
        }
    }

    private function totalsNames(): array
    {
        return ['SALES' => 'M', 'COST' => 'G', 'COURIER' => 'I', 'OTHER' => 'F', 'DRIVER' => 'J', 'BOOST' => 'K', 'EXPENSES' => 'AA', 'FULL_COST' => 'N', 'PROFIT' => 'O', 'COMMISSION' => 'P'];
    }

    private function totalsHeader(Worksheet $sheet, int $row, string $title): void
    {
        $this->headers($sheet, $row, [
            'A' => $title, 'B' => 'orders', 'C' => 'cash_due', 'D' => 'delivered_realization', 'E' => 'quantity',
            'F' => 'other_short', 'G' => 'purchase_total_short', 'H' => 'base_sale_total', 'I' => 'courier_short',
            'J' => 'fuel_short', 'K' => 'boost_short', 'L' => 'order_other_cost', 'M' => 'realization',
            'N' => 'full_cost_short', 'O' => 'running_profit', 'P' => 'commission', 'Q' => 'missing_short',
        ], 'R', self::TEAL);
    }

    private function styleTotals(Worksheet $sheet, int $row): void
    {
        $this->fill($sheet, 'A'.$row.':R'.$row, self::TOTAL);
        $this->fill($sheet, 'O'.$row, self::PROFIT);
        $sheet->getStyle('A'.$row.':R'.$row)->getFont()->setBold(true);
        $sheet->getRowDimension($row)->setRowHeight(33);
        foreach (['C','D','F','G','H','I','J','K','L','M','N','O','P'] as $col) {
            $this->formatMoney($sheet, $col.$row);
        }
    }

    private function writePayrollSheet(Spreadsheet $book, array $data): void
    {
        $sheet = $book->createSheet()->setTitle(__('accounting.export.payroll_tab'));
        $sheet->setShowGridlines(false);
        foreach (['A' => 34, 'B' => 19, 'C' => 22, 'D' => 22] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $this->banner($sheet, 2, 'D', 'IAPI.GE | '.__('accounting.export.payroll_title'));
        $this->mergedText($sheet, 'A3:D3', __('accounting.export.payroll_period', ['from' => $data['from'], 'to' => $data['to']]));
        $this->mergedText($sheet, 'A4:D4', __('accounting.export.payroll_help'));
        $sheet->getStyle('A3:D4')->getAlignment()->setWrapText(true);
        $sheet->getRowDimension(3)->setRowHeight(20);
        $sheet->getRowDimension(4)->setRowHeight(44);
        $this->headers($sheet, 6, ['A' => 'operator', 'B' => 'orders', 'C' => 'payroll_base', 'D' => 'payroll_commission'], 'D', self::NAVY);
        $sheet->freezePane('A7');
        $row = 7;
        foreach ($data['payroll'] ?? [] as $entry) {
            $this->text($sheet, 'A'.$row, (string) $entry['operator_name']);
            foreach (['B' => $entry['orders'], 'C' => $entry['base_cents'] / 100, 'D' => $entry['commission_cents'] / 100] as $col => $amount) {
                $sheet->setCellValueExplicit($col.$row, $amount, DataType::TYPE_NUMERIC);
            }
            $sheet->getRowDimension($row++)->setRowHeight(22);
        }
        if ($row === 7) {
            $this->mergedText($sheet, 'A7:D7', __('accounting.export.payroll_empty'));
            $sheet->getRowDimension(7)->setRowHeight(25);
            $row++;
        }
        $this->text($sheet, 'A'.$row, __('accounting.export.total_short'));
        foreach (['B','C','D'] as $col) {
            $this->formula($sheet, $col.$row, '=SUM('.$col.'7:'.$col.($row - 1).')');
        }
        $this->fill($sheet, 'A'.$row.':D'.$row, self::TOTAL);
        $sheet->getStyle('A7:D'.$row)->getAlignment()->setVertical('center')->setWrapText(true);
        $sheet->getStyle('A'.$row.':D'.$row)->getFont()->setBold(true);
        $sheet->getRowDimension($row)->setRowHeight(25);
        $this->formatMoney($sheet, 'C7:D'.$row);
    }

    private function addOrderBankReviews(Worksheet $sheet, array $blocks, array $dailyTotals, int $last): void
    {
        // Keep payment in F. Inserting after all financial formulas and named ranges
        // are assembled lets PhpSpreadsheet relocate their references together.
        $sheet->insertNewColumnBefore('G');
        $sheet->getColumnDimension('G')->setWidth(23);
        $this->text($sheet, 'G6', __('accounting.export.bank_review_status'));
        $sheet->setAutoFilter('A6:S'.max(7, $last));
        foreach ($dailyTotals as $row) {
            $this->fill($sheet, 'G'.$row, self::TOTAL);
        }
        if ($blocks === []) {
            return;
        }

        $labels = $this->bankReviewLabels();
        $unavailable = __('accounting.bank.not_applicable');
        $validation = $this->bankReviewValidation($labels);
        foreach ($blocks as [$first, $end, $entry]) {
            $state = MonthlyOrderBankReview::reportStatus($entry);
            $reviewable = $state !== MonthlyOrderBankReview::NOT_APPLICABLE;
            $this->text($sheet, 'G'.$first, $labels[$state] ?? $unavailable);
            if ($reviewable) {
                $sheet->setDataValidation('G'.$first, clone $validation);
            }
            // A multi-item delivery has one decision. All its lines still show
            // that status so they stay together when the review column is filtered.
            for ($row = $first + 1; $row <= $end; $row++) {
                $this->formula($sheet, 'G'.$row, '=G'.$first);
            }
        }
        $this->bankStatusStyles($sheet, 'G', $last, $this->bankReviewColours($labels, $unavailable));
    }

    private function writeBankReviewSheet(Spreadsheet $book, array $data): void
    {
        $sheet = $book->createSheet()->setTitle(__('accounting.bank.tab'));
        $sheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $sheet->setShowGridlines(false);
        $sheet->freezePane('A7');
        foreach (['A' => 15, 'B' => 22, 'C' => 32, 'D' => 21, 'E' => 23, 'F' => 22, 'G' => 16, 'H' => 20, 'I' => 21, 'J' => 41] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $this->banner($sheet, 2, 'J', 'IAPI.GE | '.__('accounting.bank.tab'));
        $this->mergedText($sheet, 'A3:J3', $data['from'].' — '.$data['to']);
        $this->mergedText($sheet, 'A4:J4', __('accounting.bank.xlsx_local_note'));
        $sheet->getStyle('A3:J4')->getAlignment()->setVertical('center')->setWrapText(true);
        $sheet->getRowDimension(3)->setRowHeight(21);
        $sheet->getRowDimension(4)->setRowHeight(30);
        $this->headers($sheet, 6, [
            'A' => 'date', 'B' => 'bank_name', 'C' => 'payment', 'D' => 'order_number', 'E' => 'customer',
            'F' => 'operator', 'G' => 'amount', 'H' => 'bank_delivery_status', 'I' => 'bank_review_status', 'J' => 'bank_review_comment',
        ], 'J', self::NAVY);

        $banks = ['bog' => 0, 'tbc' => 1, 'credo' => 2];
        $types = ['transfer' => 0, 'installment' => 1];
        $rows = $data['bank_rows'] ?? [];
        $sortKey = static fn (array $row): array => [$banks[$row['bank'] ?? ''] ?? 3, $types[$row['type'] ?? ''] ?? 2,
            $row['payment_label'] ?? '', $row['date'], $row['order_number']];
        usort($rows, static fn (array $a, array $b): int => $sortKey($a) <=> $sortKey($b));
        $reviewLabels = $this->bankReviewLabels();
        $reviewUnavailable = __('accounting.bank.not_applicable');
        $deliveryLabels = [
            'active' => __('accounting.status_active'), 'picked_up' => __('accounting.export.picked_up'),
            'delivered' => __('accounting.status_delivered'), 'held' => __('accounting.status_held'),
            'cancelled' => __('accounting.status_cancelled'), 'inactive' => __('accounting.bank.inactive_delivery'),
        ];
        $validation = $this->bankReviewValidation($reviewLabels);

        $r = 7;
        foreach ($rows as $entry) {
            $this->date($sheet, 'A'.$r, $entry['date']);
            $bankCode = $entry['bank'] ?? '';
            $bank = $entry['bank_label'] ?? (isset($banks[$bankCode]) ? __('accounting.bank.'.$bankCode) : '—');
            $type = $entry['type'] ?? '';
            $method = $entry['payment_label'] ?? (isset($types[$type]) ? __('accounting.bank.'.$type) : '—');
            $deliveryStatus = $entry['delivery_status'] ?? 'active';
            $reviewStatus = MonthlyOrderBankReview::reportStatus($entry);
            $canReview = $reviewStatus !== MonthlyOrderBankReview::NOT_APPLICABLE;
            foreach ([
                'B' => $bank, 'C' => $method, 'D' => $entry['order_number'], 'E' => $entry['customer_name'],
                'F' => $entry['operator_name'] ?? '—', 'H' => $deliveryLabels[$deliveryStatus] ?? $deliveryLabels['inactive'],
                'I' => $reviewLabels[$reviewStatus] ?? $reviewUnavailable, 'J' => $entry['comment'] ?? '',
            ] as $col => $value) {
                $this->text($sheet, $col.$r, (string) $value);
            }
            $sheet->setCellValueExplicit('G'.$r, $entry['amount_cents'] / 100, DataType::TYPE_NUMERIC);
            if ($canReview) {
                $sheet->setDataValidation('I'.$r, clone $validation);
            }
            $sheet->getRowDimension($r++)->setRowHeight(max(25, min(90, 16 * (int) ceil(mb_strlen((string) ($entry['comment'] ?? '')) / 43))));
        }
        $last = max(7, $r - 1);
        $sheet->setAutoFilter('A6:J'.$last);
        if ($rows === []) {
            $this->mergedText($sheet, 'A8:J8', __('accounting.bank.xlsx_empty'));
            $sheet->getRowDimension(8)->setRowHeight(25);

            return;
        }
        $this->formatMoney($sheet, 'G7:G'.$last);
        $this->fill($sheet, 'J7:J'.$last, self::MANUAL);
        $sheet->getStyle('A7:J'.$last)->getAlignment()->setVertical('center')->setWrapText(true);
        $sheet->getStyle('H7:I'.$last)->getFont()->setBold(true);
        $green = [self::PROFIT, 'FF124B2B'];
        $red = ['FFF8D7DA', 'FF8C2430'];
        $this->bankStatusStyles($sheet, 'H', $last, [
            $deliveryLabels['delivered'] => $green, $deliveryLabels['cancelled'] => $red,
            $deliveryLabels['held'] => ['FFE4D0FA', 'FF6023A1'],
        ]);
        $this->bankStatusStyles($sheet, 'I', $last, $this->bankReviewColours($reviewLabels, $reviewUnavailable));
    }

    private function bankReviewLabels(): array
    {
        return ['pending' => __('accounting.bank.pending'), 'confirmed' => __('accounting.bank.confirmed'),
            'rejected' => __('accounting.bank.rejected')];
    }

    private function bankReviewValidation(array $labels): DataValidation
    {
        return (new DataValidation)
            ->setType(DataValidation::TYPE_LIST)
            ->setFormula1('"'.implode(',', $labels).'"')
            ->setAllowBlank(false)
            ->setShowDropDown(true)
            ->setErrorStyle(DataValidation::STYLE_STOP)
            ->setShowErrorMessage(true)
            ->setErrorTitle(__('accounting.bank.status_error_title'))
            ->setError(__('accounting.bank.status_error'));
    }

    private function bankReviewColours(array $labels, string $unavailable): array
    {
        return [$labels['confirmed'] => [self::PROFIT, 'FF124B2B'], $labels['rejected'] => ['FFF8D7DA', 'FF8C2430'],
            $unavailable => ['FFE8EBEF', 'FF526070']];
    }

    private function bankStatusStyles(Worksheet $sheet, string $column, int $last, array $colours): void
    {
        $rules = [];
        foreach ($colours as $label => [$background, $foreground]) {
            $rule = (new Conditional)->setConditionType(Conditional::CONDITION_EXPRESSION)
                ->addCondition('$'.$column.'7="'.$label.'"');
            $rule->getStyle()->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($background);
            $rule->getStyle()->getFont()->setBold(true)->getColor()->setARGB($foreground);
            $rules[] = $rule;
        }
        $sheet->getStyle($column.'7:'.$column.$last)->setConditionalStyles($rules);
    }

    private static function validOptionalCost(string $cell): string
    {
        return 'OR('.$cell.'="",AND(ISNUMBER('.$cell.'),'.$cell.'>=0))';
    }

    private function headers(Worksheet $sheet, int $row, array $keys, string $last, string $colour): void
    {
        foreach ($keys as $col => $key) {
            $this->text($sheet, $col.$row, __('accounting.export.'.$key));
        }
        $range = 'A'.$row.':'.$last.$row;
        $this->fill($sheet, $range, $colour);
        $sheet->getStyle($range)->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle($range)->getAlignment()->setVertical('center')->setHorizontal('center')->setWrapText(true);
        $sheet->getRowDimension($row)->setRowHeight(38);
    }

    private function banner(Worksheet $sheet, int $row, string $last, string $label): void
    {
        $range = 'A'.$row.':'.$last.$row;
        $this->mergedText($sheet, $range, $label);
        $this->fill($sheet, $range, self::NAVY);
        $sheet->getStyle($range)->getFont()->setBold(true)->setSize($row === 2 ? 15 : 12)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle($range)->getAlignment()->setVertical('center');
        $sheet->getRowDimension($row)->setRowHeight(31);
    }

    private function fill(Worksheet $sheet, string $range, string $colour): void
    {
        $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($colour);
    }

    private function mergedText(Worksheet $sheet, string $range, string $value): void
    {
        $sheet->mergeCells($range);
        $this->text($sheet, strstr($range, ':', true), $value);
    }

    private function text(Worksheet $sheet, string $cell, string $value): void
    {
        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
    }

    private function formula(Worksheet $sheet, string $cell, string $formula): void
    {
        $sheet->setCellValueExplicit($cell, $formula, DataType::TYPE_FORMULA);
    }

    private function formatMoney(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->getNumberFormat()->setFormatCode(self::MONEY_FORMAT);
    }

    private function date(Worksheet $sheet, string $cell, string $date): void
    {
        $sheet->setCellValueExplicit($cell, Date::PHPToExcel(new DateTimeImmutable($date)), DataType::TYPE_NUMERIC);
        $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('dd.mm.yyyy');
    }

    private function input(Worksheet $sheet, string $cell, int|float|null $amount): void
    {
        if ($amount !== null) {
            $sheet->setCellValueExplicit($cell, $amount, DataType::TYPE_NUMERIC);
        }
        $this->fill($sheet, $cell, self::MANUAL);
        $this->formatMoney($sheet, $cell);
        $sheet->getCell($cell)->getDataValidation()->setType(DataValidation::TYPE_DECIMAL)
            ->setOperator(DataValidation::OPERATOR_BETWEEN)->setFormula1('0')->setFormula2('9999999999.99')
            ->setAllowBlank(true)->setErrorStyle(DataValidation::STYLE_STOP)->setShowErrorMessage(true)
            ->setErrorTitle(__('accounting.export.number_error_title'))->setError(__('accounting.export.number_error'));
    }

    private function name(Spreadsheet $book, Worksheet $sheet, string $name, string $cell): void
    {
        $address = preg_replace('/^([A-Z]+)([0-9]+)$/', '\$$1\$$2', $cell);
        $book->addNamedRange(new NamedRange($name, $sheet, $address));
    }
}
