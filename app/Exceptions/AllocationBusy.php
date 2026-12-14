<?php

namespace App\Exceptions;

class AllocationBusy extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Allocation is busy, try again.');
    }
}
