<?php

namespace App\Livewire\Admin\Accounting;

use App\Models\User;
use App\Services\Accounting\BankPaymentReview;
use App\Services\Accounting\DeliveryAccounting;
use App\Services\Accounting\DeliveryAccountingExport;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    private const BANK_STATUSES = ['pending', 'confirmed', 'rejected', 'not_applicable'];
    private const DELIVERY_STATUSES = ['active', 'picked_up', 'delivered', 'held', 'cancelled', 'inactive'];

    protected string $paginationTheme = 'bootstrap';

    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    #[Locked]
    public string $appliedFrom = '';

    #[Locked]
    public string $appliedTo = '';

    #[Url(as: 'section', except: 'orders')]
    public string $section = 'orders';

    #[Url(as: 'bank', except: '')]
    public string $bankGroup = '';

    #[Url(as: 'payment', except: '')]
    public string $paymentMethod = '';

    #[Url(as: 'bank_status', except: '')]
    public string $bankStatus = '';

    #[Url(as: 'delivery_status', except: '')]
    public string $deliveryStatus = '';

    #[Locked]
    public ?int $rejectingDelivery = null;

    public string $rejectionReason = '';

    public function mount(): void
    {
        $this->owner();
        $date = CarbonImmutable::now('Asia/Tbilisi')->toDateString();
        $this->from = $this->from === '' ? $date : $this->from;
        $this->to = $this->to === '' ? $this->from : $this->to;
        try {
            $this->applyValidatedFilters();
        } catch (ValidationException $exception) {
            $this->useToday();
            $this->setErrorBag($exception->validator->errors());
        }
    }

    protected function owner(): User
    {
        $user = auth()->user();
        abort_unless($user && $user->isAdmin(), 403);

        return $user;
    }

    protected function applyValidatedFilters(): void
    {
        $this->owner();
        $this->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        app(DeliveryAccounting::class)->validatePeriod($this->from, $this->to);
        $this->appliedFrom = $this->from;
        $this->appliedTo = $this->to;
    }

    protected function validationAttributes(): array
    {
        return ['from' => __('accounting.from'), 'to' => __('accounting.to')];
    }

    protected function useToday(): void
    {
        $date = CarbonImmutable::now('Asia/Tbilisi')->toDateString();
        $this->from = $this->to = $this->appliedFrom = $this->appliedTo = $date;
    }

    public function applyFilters(): void
    {
        $this->owner();
        $this->applyValidatedFilters();
        $this->clearBankRejection();
        $this->resetPage();
        $this->resetPage('bankPage');
    }

    public function today(): void
    {
        $this->owner();
        $this->useToday();
        $this->clearBankRejection();
        $this->resetValidation();
        $this->resetPage();
        $this->resetPage('bankPage');
    }

    public function resetFilters(): void
    {
        $this->owner();
        $this->today();
    }

    public function download()
    {
        $user = $this->owner();

        return app(DeliveryAccountingExport::class)->download($this->appliedFrom, $this->appliedTo, $user);
    }

    public function showSection(string $section): void
    {
        $this->owner();
        abort_unless(in_array($section, ['orders', 'bank'], true), 404);
        $this->section = $section;
        $this->clearBankRejection();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['bankGroup', 'paymentMethod', 'bankStatus', 'deliveryStatus'], true)) {
            $this->owner();
            $this->resetPage('bankPage');
            $this->clearBankRejection();
        }
    }

    public function approveBankPayment(int $deliveryId): void
    {
        $actor = $this->owner();
        $this->clearBankRejection();
        try {
            app(BankPaymentReview::class)->approve($deliveryId, $actor);
        } catch (ValidationException $exception) {
            $this->addBankActionError($exception);

            return;
        }
        $this->resetPage('bankPage');
        session()->flash('bankReviewMessage', __('bank_review.saved_confirmed'));
    }

    public function beginBankRejection(int $deliveryId): void
    {
        $this->owner();
        abort_if($deliveryId < 1, 404);
        $this->clearBankRejection();
        $this->rejectingDelivery = $deliveryId;
    }

    public function cancelBankRejection(): void
    {
        $this->owner();
        $this->clearBankRejection();
    }

    public function rejectBankPayment(): void
    {
        $actor = $this->owner();
        abort_unless($this->rejectingDelivery !== null, 404);
        $this->rejectionReason = trim($this->rejectionReason);
        $this->validate(['rejectionReason' => ['required', 'string', 'max:2000']], attributes: [
            'rejectionReason' => __('bank_review.reason'),
        ]);
        $this->resetValidation('bankAction');
        try {
            app(BankPaymentReview::class)->reject($this->rejectingDelivery, $actor, $this->rejectionReason);
        } catch (ValidationException $exception) {
            $this->addBankActionError($exception);

            return;
        }
        $this->clearBankRejection();
        $this->resetPage('bankPage');
        session()->flash('bankReviewMessage', __('bank_review.saved_rejected'));
    }

    private function clearBankRejection(): void
    {
        $this->rejectingDelivery = null;
        $this->rejectionReason = '';
        $this->resetValidation(['rejectionReason', 'bankAction']);
    }

    private function addBankActionError(ValidationException $exception): void
    {
        $this->addError('bankAction', collect($exception->errors())->flatten()->first() ?? __('bank_review.save_failed'));
    }

    public function render()
    {
        $user = $this->owner();
        if ($this->appliedFrom === '' || $this->appliedTo === '') {
            $this->useToday();
        }
        if ($this->section === 'bank') {
            $review = app(BankPaymentReview::class);
            $groups = BankPaymentReview::groups();
            $rows = collect($review->report($this->appliedFrom, $this->appliedTo, $user));
            $methods = $rows->filter(fn (array $row): bool => $row['payment_code'] !== '')
                ->mapWithKeys(fn (array $row): array => [
                    $row['payment_code'] => $row['payment_code'] === 'transfer'
                        ? __('bank_review.transfer') : $row['payment_label'],
                ])->sort();
            if (array_key_exists($this->bankGroup, $groups)) {
                $rows = $rows->whereStrict('bank', $this->bankGroup);
            }
            if ($methods->has($this->paymentMethod)) {
                $rows = $rows->whereStrict('payment_code', $this->paymentMethod);
            }
            if (in_array($this->bankStatus, self::BANK_STATUSES, true)) {
                $rows = $rows->whereStrict('status', $this->bankStatus);
            }
            if (in_array($this->deliveryStatus, self::DELIVERY_STATUSES, true)) {
                $rows = $rows->whereStrict('delivery_status', $this->deliveryStatus);
            }
            $page = $this->getPage('bankPage');
            $payments = new LengthAwarePaginator($rows->forPage($page, 25)->values(), $rows->count(), 25, $page, [
                'pageName' => 'bankPage', 'path' => request()->url(), 'query' => request()->query(),
            ]);

            return view('livewire.admin.accounting.index', [
                'bankView' => true, 'payments' => $payments, 'bankGroups' => $groups,
                'paymentMethods' => $methods, 'bankStatuses' => self::BANK_STATUSES, 'deliveryStatuses' => self::DELIVERY_STATUSES,
            ])->layout('layouts.admin', ['title' => __('accounting.title')]);
        }
        $data = app(DeliveryAccounting::class)->data($this->appliedFrom, $this->appliedTo, $user);
        $page = $this->getPage();
        $orders = new LengthAwarePaginator($data['orders']->forPage($page, 25)->values(), $data['orders']->count(), 25, $page, [
            'path' => request()->url(), 'query' => request()->query(),
        ]);

        return view('livewire.admin.accounting.index', [
            ...$data, 'orders' => $orders, 'bankView' => false,
        ])->layout('layouts.admin', ['title' => __('accounting.title')]);
    }
}
