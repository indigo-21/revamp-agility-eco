<?php

namespace App\Exceptions;

/** Something the email needs does not exist, so retrying cannot help. */
class MissingEmailData extends \RuntimeException {}
