<?php

namespace App\Support;

final class ComposedEmail
{
    /**
     * @param  array<string, string>  $data
     */
    public function __construct(
        public readonly string $to,
        public readonly string $subject,
        public readonly string $template,
        public readonly array $data,
    ) {}
}
