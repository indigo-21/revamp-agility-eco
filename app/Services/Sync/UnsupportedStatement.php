<?php

namespace App\Services\Sync;

/** The message is logged and stored, so it never quotes the statement. */
class UnsupportedStatement extends \RuntimeException
{
}
