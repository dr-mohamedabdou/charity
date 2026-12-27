<?php

namespace App\Domain\Documents\Scanning;

/** What the scanner said about one file. */
final readonly class ScanResult
{
    public const CLEAN = 'clean';

    public const INFECTED = 'infected';

    /** Encrypted, or beyond a limit of the scanner. */
    public const UNSCANNABLE = 'unscannable';

    /** No answer about the file. Worth another attempt. */
    public const FAILED = 'failed';

    public function __construct(public string $result, public ?string $finding = null) {}
}
