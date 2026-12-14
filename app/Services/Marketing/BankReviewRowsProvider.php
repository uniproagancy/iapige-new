<?php

namespace App\Services\Marketing;

use App\Services\Accounting\BankPaymentReview;

class BankReviewRowsProvider
{
    public function read(string $from,string $to): array
    {
        // Reuse verified existing review semantics, no bank calls or status changes.
        return app(BankPaymentReview::class)->rowsForSync($from,$to);
    }
}
