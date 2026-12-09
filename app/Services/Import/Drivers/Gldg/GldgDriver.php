<?php

namespace App\Services\Import\Drivers\Gldg;

use App\Models\Supplier;
use App\Services\Import\ProductPayload;
use App\Services\Import\SupplierDriver;

/*
 | GLDG's catalogue sits behind a dealer login that this server does not hold,
 | so a scheduled run has nothing it can fetch. Products arrive only through
 | the JSON import page (see GldgJson); a run is a harmless no-op.
 */
class GldgDriver implements SupplierDriver
{
    public function __construct(public Supplier $supplier) {}

    public function ids(): iterable
    {
        return [];
    }

    public function fetch(string $externalId): ?ProductPayload
    {
        return null;
    }
}
