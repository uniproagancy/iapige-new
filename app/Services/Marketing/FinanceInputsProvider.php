<?php

namespace App\Services\Marketing;

use App\Services\Accounting\FinanceSheetInputs;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class FinanceInputsProvider
{
    public function read(string $from,string $to): array
    {
        try {
            // Existing read-only workbook, no new workbook and no writes.
            return Cache::remember('iapi:marketing:finance-inputs:'.$from.':'.$to,now()->addMinutes(5),
                fn()=>app(FinanceSheetInputs::class)->read($from,$to));
        } catch(\Throwable $error) {
            Log::warning('IAPI marketing finance input unavailable',['error_type'=>get_class($error)]);
            return ['available'=>false,'items'=>[],'item_cost_is_unit'=>[],'deliveries'=>[],'days'=>[]];
        }
    }
}
