<?php

namespace App\Services\Facebook;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class MetaCurrency
{
    public const NBG_URL = 'https://nbg.gov.ge/gw/api/ct/monetarypolicy/currencies/en/json/';

    private function cache()
    {
        return Cache::store(config('services.facebook.fx_cache_store', 'file'));
    }

    public function eventDate(int $timestamp): string
    {
        return CarbonImmutable::createFromTimestamp($timestamp, 'Asia/Tbilisi')->toDateString();
    }

    private function key(string $date): string
    {
        return 'meta:nbg:usd:'.$date;
    }

    /** Warm outside checkout; the hot path never makes a request to the bank. */
    public function warm(string $date): bool
    {
        if ($this->rateFor($date) !== null) {
            return true;
        }

        try {
            $response = Http::connectTimeout(3)->timeout(8)->get(self::NBG_URL, ['date' => $date]);
            if (! $response->successful()) {
                return false;
            }

            foreach ((array) $response->json() as $day) {
                $published = substr((string) ($day['date'] ?? ''), 0, 10);
                $today = $this->eventDate(time());
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $published) || $published > $date
                    || CarbonImmutable::parse($published)->diffInDays(CarbonImmutable::parse($date), true) > 7
                    || ($date > $today && $published !== $date)) {
                    continue;
                }
                foreach ((array) ($day['currencies'] ?? []) as $row) {
                    if (($row['code'] ?? null) !== 'USD' || (int) ($row['quantity'] ?? 0) !== 1) {
                        continue;
                    }
                    $from = substr((string) ($row['validFromDate'] ?? ''), 0, 10);
                    if ($from !== $published || ! is_numeric($row['rate'] ?? null)) {
                        continue;
                    }
                    $rate = (float) $row['rate'];
                    if (! is_finite($rate) || $rate <= 0) {
                        continue;
                    }
                    $this->cache()->put($this->key($date), ['rate' => $rate, 'valid_from' => $from, 'requested_date' => $date], now()->addDays(14));
                    Log::info('Meta NBG USD exchange rate cached', ['effective_date' => $date, 'rate' => $rate]);

                    return true;
                }
            }
        } catch (\Throwable $error) {
            Log::warning('Meta official currency quote unavailable', ['effective_date' => $date, 'error_type' => get_class($error)]);
        }

        return false;
    }

    /** Read the already verified daily NBG quote without any network request. */
    public function cachedRate(string $date): ?float
    {
        return $this->rateFor($date);
    }

    private function rateFor(string $date): ?float
    {
        $quote = $this->cache()->get($this->key($date));
        if (! is_array($quote) || ($quote['requested_date'] ?? null) !== $date || ! is_string($quote['valid_from'] ?? null) || $quote['valid_from'] > $date
            || ! is_numeric($quote['rate'] ?? null) || ! is_finite((float) $quote['rate']) || (float) $quote['rate'] <= 0) {
            return null;
        }

        return (float) $quote['rate'];
    }

    /**
     * Convert Meta-only monetary fields once with the official date-specific quote.
     * Never change the stored order total, original checkout quote or catalog currency.
     */
    public function convert(array $data, int $timestamp): array
    {
        if (($data['currency'] ?? null) !== 'GEL' || ! is_numeric($data['value'] ?? null)) {
            return $data;
        }

        $date = $this->eventDate($timestamp);
        try {
            $rate = $this->rateFor($date);
            if ($rate === null) {
                // Keep the true original amount rather than inventing a rate or losing the event.
                if ($this->cache()->add('meta:nbg:missing:'.$date, true, now()->addHour())) {
                    Log::warning('Meta FX fallback retains original GEL', ['effective_date' => $date]);
                }

                return $data;
            }
        } catch (\Throwable $error) {
            return $data;
        }

        $data['currency'] = 'USD';
        $data['value'] = round((float) $data['value'] / $rate, 2);
        if (isset($data['contents']) && is_array($data['contents'])) {
            foreach ($data['contents'] as &$item) {
                if (is_array($item) && is_numeric($item['item_price'] ?? null)) {
                    $item['item_price'] = round((float) $item['item_price'] / $rate, 2);
                }
            }
            unset($item);
        }

        return $data;
    }
}
