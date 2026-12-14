<?php

namespace App\Services\Sync;

/** The row this one belongs to has not arrived yet; the phone should try again. */
class NotReady extends \RuntimeException
{
    public function __construct(string $message, public readonly string $parentId)
    {
        parent::__construct($message);
    }
}
