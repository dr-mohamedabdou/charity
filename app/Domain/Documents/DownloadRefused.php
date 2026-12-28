<?php

namespace App\Domain\Documents;

use RuntimeException;

/** The refusal is in the document's history already. Its request must not be rolled back, or that would be lost. */
class DownloadRefused extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}
