<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Services\Payments\Drivers\TbcInstallment;
use App\Services\Payments\InstallmentBankStatus;
use App\Services\Payments\PaymentManager;
use App\Support\Redact;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;

class CheckPayments extends Command
{
    private const TBC_DRIVER = 'tbc-installment';

    // Legacy paid attempts can have been recorded as paid from bank approval, code 2.
    private const LEGACY_PAID_STATES = [
        'bank_approved', 'awaiting_merchant', 'awaiting_disbursement', 'awaiting_contract',
        'awaiting_documents', 'verifying_documents', 'documents_declined',
    ];

    private const CLOSED_ATTEMPT_STATUSES = [PaymentTransaction::FAILED, PaymentTransaction::CANCELLED];

    protected $signature = 'payments:check {--hours= : how far back to look, in hours}';

    protected $description = 'Confirm pending payments with their providers';

    public function handle(PaymentManager $payments): int
    {
        $hours = (int) ($this->option('hours') ?: config('shop.payment_check_hours', 168));
        $this->checkWithinHours($payments, $hours);

        if (! $this->input->hasParameterOption('--hours')) {
            $this->continueTbcApplications($payments, $hours);
        }

        return self::SUCCESS;
    }

    private function checkWithinHours(PaymentManager $payments, int $hours): void
    {
        $query = PaymentTransaction::where('status', PaymentTransaction::PENDING)
            ->where('created_at', '>=', now()->subHours($hours))
            ->with('order');

        $waiting = (clone $query)->count();

        if (! $waiting) {
            $this->info('Nothing pending.');

            return;
        }

        $paid = 0;

        /* There can be thousands of these; they are walked rather than loaded. */
        foreach ($query->lazyById(200) as $transaction) {
            if (! $payments->has($transaction->driver)) {
                continue;
            }

            try {
                $confirmed = $payments->driver($transaction->driver)->confirm($transaction);

                if ($confirmed) {
                    $payments->settle($transaction, true);
                    $paid++;
                }
            } catch (\Throwable $e) {
                $this->warn("#{$transaction->id}: {$e->getMessage()}");
            }
        }

        $this->info("{$waiting} checked, {$paid} confirmed.");
    }

    private function continueTbcApplications(PaymentManager $payments, int $hours): void
    {
        if (! $payments->has(self::TBC_DRIVER)) {
            return;
        }

        $now = now()->toImmutable();
        $regularCutoff = $now->subHours($hours);
        $lastHourlyCheck = $now->subHour();
        $query = $this->currentTbcAttempts()
            ->where('created_at', '>=', $now->subDays(31))
            ->where(fn (Builder $recent) => $recent->whereNull('checked_at')->orWhere('checked_at', '<=', $lastHourlyCheck))
            ->where(fn (Builder $eligible) => $eligible
                ->where(fn (Builder $active) => $active
                    ->whereRelation('order', 'status', '!=', Order::CANCELLED)
                    ->where(fn (Builder $attempt) => $attempt
                        ->where(fn (Builder $older) => $older
                            ->where('status', PaymentTransaction::PENDING)
                            ->where('created_at', '<', $regularCutoff)
                            ->whereRelation('order', 'is_paid', false))
                        ->orWhere(fn (Builder $legacy) => $legacy
                            ->where('status', PaymentTransaction::SUCCESS)
                            ->whereRelation('order', 'is_paid', true))))
                ->orWhere(fn (Builder $cancelled) => $cancelled
                    ->whereIn('status', self::CLOSED_ATTEMPT_STATUSES)
                    ->whereRelation('order', 'status', Order::CANCELLED)));

        $checked = $paid = 0;
        $unpaidStates = ['in_review', ...self::LEGACY_PAID_STATES];
        foreach ($query->lazyById(200) as $transaction) {
            $legacyPaid = $transaction->status === PaymentTransaction::SUCCESS;
            $locallyCancelled = in_array($transaction->status, self::CLOSED_ATTEMPT_STATUSES, true);
            $state = InstallmentBankStatus::fromTransaction($transaction);
            $eligibleStates = $legacyPaid ? self::LEGACY_PAID_STATES : $unpaidStates;
            if (! in_array($state, $eligibleStates, true)) {
                continue;
            }

            try {
                // Throttle temporary bank failures without stamping a stale reply as verified.
                if (! Cache::add('payments:tbc-continuation:'.$transaction->id, true, 3600)) {
                    continue;
                }

                $checked++;
                $driver = $payments->driver(self::TBC_DRIVER);
                if ($locallyCancelled) {
                    if ($driver instanceof TbcInstallment) {
                        $driver->refreshBankReply($transaction);
                    }
                    continue;
                }

                $confirmed = $driver->confirm($transaction);
                if (! $confirmed || $legacyPaid) {
                    continue;
                }

                $current = $this->currentTbcAttempts()
                    ->whereKey($transaction->id)
                    ->where('external_id', $transaction->external_id)
                    ->where('status', PaymentTransaction::PENDING)
                    ->whereRelation('order', 'status', '!=', Order::CANCELLED)
                    ->whereRelation('order', 'is_paid', false)
                    ->first();
                if ($current) {
                    $payments->settle($current, true);
                    $paid++;
                }
            } catch (\Throwable $e) {
                $this->warn("#{$transaction->id}: ".Redact::secrets($e->getMessage()));
            }
        }

        if ($checked) {
            $this->info("{$checked} additional TBC applications checked, {$paid} confirmed.");
        }
    }

    private function currentTbcAttempts(): Builder
    {
        return PaymentTransaction::query()
            ->where('driver', self::TBC_DRIVER)
            ->whereNotNull('external_id')
            ->whereRaw("TRIM(external_id) <> ''")
            ->whereRelation('order', 'payment', 'tbc_installment')
            ->whereNotExists(function (QueryBuilder $newer): void {
                $newer->selectRaw('1')
                    ->from('payment_transactions as newer_attempt')
                    ->whereColumn('newer_attempt.order_id', 'payment_transactions.order_id')
                    ->whereColumn('newer_attempt.driver', 'payment_transactions.driver')
                    ->whereColumn('newer_attempt.id', '>', 'payment_transactions.id');
            });
    }
}
