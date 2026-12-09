<?php

namespace App\Services\Payments\Drivers;

use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Services\Payments\InstallmentBankStatus;
use App\Services\Payments\PaymentDriver;
use App\Services\Payments\PaymentLines;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class TbcInstallment implements PaymentDriver
{
    public function start(Order $order, array $options = []): PaymentTransaction
    {
        $products = $this->products($order);

        $total = round(array_sum(array_column($products, 'price')), 2);

        $payload = [
            'merchantKey' => (string) config('tbc.installment.merchant_key'),
            'priceTotal' => $total,
            'campaignId' => (string) config('tbc.installment.campaign_id'),
            'invoiceId' => (string) $order->number,
            'products' => $products,
        ];

        $response = $this->authorized(fn (PendingRequest $http) => $http
            ->acceptJson()
            ->timeout(30)
            ->post($this->url('/v1/online-installments/applications'), $payload)
        );

        $data = $response->json() ?? [];

        $redirect = $response->header('Location');

        if (! $response->successful() || empty($data['sessionId']) || ! $redirect) {
            Log::channel('payments')->error('tbc refused the application', [
                'order' => $order->number,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            throw new RuntimeException(__('checkout.payment_failed'));
        }

        return PaymentTransaction::create([
            'order_id' => $order->id,
            'driver' => 'tbc-installment',
            'external_id' => $data['sessionId'],
            'amount' => $total,
            'status' => PaymentTransaction::PENDING,
            'request' => $payload,
            'response' => $data,
            'redirect_url' => $redirect,
        ]);
    }

    /* TBC checks priceTotal against the sum of the products' prices and does
       not multiply by quantity: two of one lamp, sent as 101.85 x 2 with a
       total of 203.70, came out 101.85 short and every such application was
       refused. Each unit goes as a line of its own, so the sum is the total
       however the bank reads "quantity". */
    protected function products(Order $order): array
    {
        $fee = (float) config('tbc.installment.handling_fee', 0.05);
        $products = [];

        foreach (app(PaymentLines::class)->of($order) as $line) {
            for ($unit = 0; $unit < $line['qty']; $unit++) {
                $products[] = [
                    'name' => mb_substr($line['item']->name, 0, 100),
                    'price' => round($line['price'] * (1 + $fee), 2),
                    'quantity' => 1,
                ];
            }
        }

        return $products;
    }

    public function confirm(PaymentTransaction $transaction): bool
    {
        $state = $this->checkBankReply($transaction);
        if (($status = InstallmentBankStatus::transactionStatus($state)) !== null) {
            $transaction->newQuery()->whereKey($transaction->getKey())
                ->whereIn('status', [PaymentTransaction::PENDING, PaymentTransaction::FAILED])
                ->where('status', '!=', $status)
                ->update(['status' => $status]);
        }

        return $state === InstallmentBankStatus::DISBURSED;
    }

    public function refreshBankReply(PaymentTransaction $transaction): void
    {
        $this->checkBankReply($transaction, requireKnownStatus: true);
    }

    private function checkBankReply(PaymentTransaction $transaction, bool $requireKnownStatus = false): ?string
    {
        if (! $transaction->external_id) {
            return null;
        }

        $response = $this->authorized(fn (PendingRequest $http) => $http
            ->acceptJson()
            ->timeout(20)
            ->withBody(
                json_encode(['merchantKey' => (string) config('tbc.installment.merchant_key')]),
                'application/json',
            )
            ->get($this->url("/v1/online-installments/applications/{$transaction->external_id}/status"))
        );

        if (! $response->successful()) {
            Log::channel('payments')->warning('tbc status unavailable', [
                'transaction' => $transaction->id,
                'status' => $response->status(),
            ]);

            return null;
        }

        $data = $response->json();
        if (! is_array($data)) {
            return null;
        }

        $state = InstallmentBankStatus::fromTbcResponse($data);
        if ($requireKnownStatus && $state === null) {
            return null;
        }

        $transaction->update([
            'response' => array_merge((array) $transaction->response, ['last_check' => $data]),
            'checked_at' => now(),
        ]);

        return $state;
    }

    public function handleCallback(array $payload): ?PaymentTransaction
    {
        return null;
    }

    public function cancel(PaymentTransaction $transaction): bool
    {
        if (! $transaction->external_id) {
            return false;
        }

        $response = $this->authorized(fn (PendingRequest $http) => $http
            ->acceptJson()
            ->asForm()
            ->timeout(20)
            ->post(
                $this->url("/v1/online-installments/applications/{$transaction->external_id}/cancel"),
                ['merchantKey' => (string) config('tbc.installment.merchant_key')],
            )
        );

        if ($response->successful()) {
            $transaction->newQuery()->whereKey($transaction->getKey())
                ->whereIn('status', [PaymentTransaction::PENDING, PaymentTransaction::FAILED])
                ->update(['status' => PaymentTransaction::CANCELLED]);
        }

        return $response->successful();
    }

    /* A 401 means the cached token was refused before anything was
       created, so one retry with a fresh token is safe. */
    protected function authorized(callable $send): Response
    {
        $response = $send(Http::withToken($this->token()));

        if ($response->status() === 401) {
            Cache::forget('tbc:installment:token');
            $response = $send(Http::withToken($this->token()));
        }

        return $response;
    }

    protected function token(): string
    {
        if ($cached = Cache::get('tbc:installment:token')) {
            return $cached;
        }

        $response = Http::acceptJson()
            ->asForm()
            ->timeout(30)
            ->retry(2, 1000, throw: false)
            ->post($this->url('/oauth/token'), [
                'client_id' => config('tbc.installment.client_id'),
                'client_secret' => config('tbc.installment.client_secret'),
                'merchant-key' => config('tbc.installment.merchant_key'),
                'grant_type' => 'client_credentials',
                'scope' => 'online_installments',
            ]);

        if (! $response->successful() || ! $response->json('access_token')) {
            Log::channel('payments')->error('tbc authentication failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            throw new RuntimeException('Could not authenticate with TBC.');
        }

        $token = (string) $response->json('access_token');
        /* TBC hands out tokens valid for 30 days but can revoke them sooner;
           a month-long cache kept a dead token answering 401 to every
           application. An hour bounds how long a revoked one can linger. */
        $ttl = min(3600, max(30, (int) $response->json('expires_in', 3600) - 60));

        Cache::put('tbc:installment:token', $token, now()->addSeconds($ttl));

        return $token;
    }

    protected function url(string $path): string
    {
        return rtrim((string) config('tbc.base_url'), '/').$path;
    }
}
