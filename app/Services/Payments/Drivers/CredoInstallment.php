<?php

namespace App\Services\Payments\Drivers;

use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Services\Payments\InstallmentBankStatus;
use App\Services\Payments\PaymentDriver;
use App\Services\Payments\PaymentLines;
use App\Support\Redact;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

class CredoInstallment implements PaymentDriver
{
    /* Credo sells more than one product through the same widget. They differ
       only by the shop they are booked against, so the rest is shared. */
    public function configKey(): string
    {
        return 'credo';
    }

    public function driverName(): string
    {
        return 'credo-installment';
    }

    public function formRoute(): string
    {
        return 'payment.credo.form';
    }

    public function shopId(): string
    {
        return (string) config($this->configKey().'.merchant_id');
    }

    public function widgetUrl(): string
    {
        return (string) config($this->configKey().'.widget_url');
    }

    public function fieldName(): string
    {
        return (string) config($this->configKey().'.field', 'credoinstallment');
    }

    public function label(): string
    {
        return (string) config($this->configKey().'.label', 'Credo');
    }

    protected function fee(): float
    {
        return (float) config($this->configKey().'.fee', 0.10);
    }

    public function start(Order $order, array $options = []): PaymentTransaction
    {
        $code = $this->attemptCode($order);

        return PaymentTransaction::create([
            'order_id' => $order->id,
            'driver' => $this->driverName(),

            'external_id' => $code,
            'amount' => $this->total($order),
            'status' => PaymentTransaction::PENDING,
            'request' => $this->payload($order, $code),

            /* Signed, because whoever pays may not be whoever ordered: the
               customer opening the pay link on another phone, or an operator
               pressing "pay here". Both were turned away at the form. */
            'redirect_url' => URL::temporarySignedRoute($this->formRoute(), now()->addHours(6), ['number' => $order->number]),
        ]);
    }

    /* What Credo calls each step of an application. Only one of them means
       the money has moved. */
    public const FINISHED = 5;

    public const SIGNED = 12;

    public const REJECTED = 6;

    public const CANCELLED = 7;

    public function statusUrl(): string
    {
        return (string) config($this->configKey().'.status_url');
    }

    protected function secret(): string
    {
        return (string) config($this->configKey().'.secret');
    }

    public function hashFor(string $orderCode): string
    {
        return md5($this->shopId().$orderCode.$this->secret());
    }

    /*
     | Credo has no callback that can be trusted on its own, so the shop asks
     | where the application stands. Only "finished" means the funds have been
     | transferred; a signed contract says to dispatch the goods, which is the
     | shop's cue but not a payment.
     */
    public function confirm(PaymentTransaction $transaction): bool
    {
        /* Without a secret there is nothing to sign the question with, and
           Credo issued one for the split product only. Said plainly, so the
           sweeper's silence is not mistaken for a refusal: these are settled
           by hand until Credo hands a secret over. */
        if (! $this->shopId() || ! $this->secret()) {
            Log::channel('payments')->info('credo cannot be asked, so nothing is confirmed here', [
                'driver' => $this->driverName(),
                'order' => $transaction->external_id,
                'missing' => ! $this->shopId() ? 'merchant id' : 'secret',
            ]);

            return false;
        }

        $code = (string) $transaction->external_id;
        if ($code === '') {
            return false;
        }


        try {
            $response = Http::timeout((int) config($this->configKey().'.timeout', 20))
                ->get($this->statusUrl(), [
                    'merchantId' => $this->shopId(),
                    'orderCode' => $code,
                    'hash' => $this->hashFor($code),
                ]);
        } catch (\Throwable $e) {
            Log::channel('payments')->warning('credo status unreachable', [
                'order' => $code,
                'error' => Redact::secrets($e->getMessage()),
            ]);

            return false;
        }

        $body = $response->json();

        if ($response->status() === 404 && is_array($body)
            && InstallmentBankStatus::fromCredoResponse($body) === InstallmentBankStatus::CREDO_APPLICATION_NOT_FOUND) {
            $this->storeResponse($transaction, 'status', $body, applicationNotFound: true);

            return false;
        }

        if (! $response->successful() || ! is_array($body) || ! in_array($body['status'] ?? null, [200, '200'], true)) {
            Log::channel('payments')->info('credo has no verdict yet', [
                'order' => $code,
                'status' => $body['status'] ?? $response->status(),
                'message' => $body['message'] ?? null,
            ]);

            return false;
        }

        return $this->readStatus($transaction, $body);
    }

    protected function readStatus(PaymentTransaction $transaction, array $body): bool
    {
        $this->storeResponse($transaction, 'status', $body);

        $state = InstallmentBankStatus::fromCredoResponse($body);
        if (($status = InstallmentBankStatus::transactionStatus($state)) !== null) {
            // Preserve the existing local convention for rejected Credo applications.
            $status = $status === PaymentTransaction::FAILED ? PaymentTransaction::CANCELLED : $status;
            $transaction->newQuery()->whereKey($transaction->getKey())
                ->whereIn('status', [PaymentTransaction::PENDING, PaymentTransaction::FAILED])
                ->where('status', '!=', $status)
                ->update(['status' => $status]);
        }

        if ($state === InstallmentBankStatus::CONTRACT_SIGNED) {
            $this->noteSigned($transaction);
        }

        return $state === InstallmentBankStatus::DISBURSED;
    }

    /* Said once, not on every check. */
    protected function noteSigned(PaymentTransaction $transaction): void
    {
        $order = $transaction->order;

        if (! $order || $order->events()->where('type', 'payment')->where('note', __('order.credo_signed'))->exists()) {
            return;
        }

        $order->events()->create([
            'type' => 'payment',
            'note' => __('order.credo_signed'),
        ]);
    }

    public function handleCallback(array $payload): ?PaymentTransaction
    {
        $code = $payload['orderCode'] ?? $payload['order_code'] ?? null;

        if (! $code) {
            return null;
        }

        $transaction = PaymentTransaction::where('driver', $this->driverName())
            ->where('external_id', $code)
            ->first();

        if ($transaction) {
            $this->storeResponse($transaction, 'callback', $payload);
        }

        return $transaction;
    }

    private function storeResponse(PaymentTransaction $transaction, string $key, array $body, bool $applicationNotFound = false): void
    {
        $transaction->getConnection()->transaction(function () use ($transaction, $key, $body, $applicationNotFound): void {
            $current = $transaction->newQuery()->whereKey($transaction->getKey())->lockForUpdate()->firstOrFail();
            $response = (array) $current->response;

            // A lookup that finds no record cannot revoke an earlier application reply.
            if ($applicationNotFound && in_array($response['status']['status'] ?? null, [200, '200'], true)) {
                return;
            }

            $response[$key] = $body;
            $current->response = $response;
            if ($key === 'status') {
                $current->checked_at = now();
            }
            $current->save();
            $transaction->setRawAttributes($current->getAttributes(), true);
        });
    }

    /*
     | Each application at Credo under a code of its own.
     |
     | Credo keeps an application for ten or fifteen minutes and then lets it
     | lapse, but the code stays taken: a second one sent under the order's
     | number met a page that was not there. The first attempt keeps the
     | number itself; each one after it gets -2, -3 and so on behind it.
     */
    protected function attemptCode(Order $order): string
    {
        $taken = PaymentTransaction::where('driver', $this->driverName())
            ->where(fn ($q) => $q->where('external_id', $order->number)
                ->orWhere('external_id', 'like', $order->number.'-%'))
            ->pluck('external_id')
            ->flip();

        $code = (string) $order->number;

        for ($n = 2; isset($taken[$code]); $n++) {
            $code = $order->number.'-'.$n;
        }

        return $code;
    }

    /* The code of the attempt now open, which the form hands to Credo. */
    protected function currentCode(Order $order): string
    {
        return (string) ($order->transactions()
            ->where('driver', $this->driverName())
            ->where('status', PaymentTransaction::PENDING)
            ->latest('id')
            ->value('external_id') ?? $order->number);
    }

    public function payload(Order $order, ?string $code = null): array
    {
        $fee = $this->fee();

        $products = array_map(fn (array $line) => [
            'id' => (string) $line['item']->product_id,
            'title' => mb_substr($line['item']->name, 0, 100),
            'amount' => $line['qty'],
            'price' => (int) round(($line['price'] * (1 + $fee)) * 100),
            'type' => '0',
        ], app(PaymentLines::class)->of($order));

        return [
            'merchantId' => $this->shopId(),
            'orderCode' => $code ?? $this->currentCode($order),
            'check' => $this->checksum($products),
            'products' => $products,
        ];
    }

    /*
     | The basket's signature: every field of a line, then the secret, for
     | each line in turn.
     |
     |   MD5(id + title + amount + price + type + secret   [line 1]
     |     + id + title + amount + price + type + secret   [line 2] …)
     |
     | Credo's written formula shows the secret once at the end, which comes
     | to the same thing for a basket of one -- and these baskets hold one.
     | This is the form Credo accepts.
     |
     | A shop with no secret of its own signs with the basket alone.
     */
    protected function checksum(array $products): string
    {
        $string = '';
        $secret = $this->secret();

        foreach ($products as $product) {
            $string .= $product['id'].$product['title'].$product['amount'].$product['price'].$product['type'].$secret;
        }

        return md5($string);
    }

    public function total(Order $order): float
    {
        return round((float) $order->total * (1 + $this->fee()), 2);
    }
}
