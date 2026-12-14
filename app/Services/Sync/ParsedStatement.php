<?php

namespace App\Services\Sync;

final class ParsedStatement
{
    /**
     * @param  array<string, string|int|float|null>  $values
     * @param  list<string>  $increments
     */
    public function __construct(
        public readonly string $operation,
        public readonly string $table,
        public readonly array $values,
        public readonly array $increments = [],
        public readonly ?string $keyColumn = null,
        public readonly string|int|null $key = null,
        public readonly bool $openOnly = false,
    ) {
    }
}
