<?php

namespace App\Services\Import;

/*
 | One supplier answer, uploaded by hand, read into a product.
 |
 | Each shop front answers in its own shape, so the JSON import page picks the
 | reader by supplier and treats every one of them the same way afterwards.
 */
interface JsonAnswerReader
{
    /**
     * What the shop would make of this answer, without writing anything.
     *
     * @return array{payload: ?ProductPayload, errors: array<int, string>, seen: array<string, mixed>}
     */
    public function read(string $json): array;
}
