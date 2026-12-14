<?php

namespace App\Exceptions;

/**
 * Raised so the queue retries. Its message is safe to log: the original error
 * can contain a recipient address, so that is kept on the dispatch row only.
 */
class EmailSendFailed extends \RuntimeException {}
