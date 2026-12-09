<?php

namespace App\Exceptions;

use RuntimeException;

class DocumentReaderUnavailable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('The document reader could not be reached. Try again in a few minutes.'));
    }
}
