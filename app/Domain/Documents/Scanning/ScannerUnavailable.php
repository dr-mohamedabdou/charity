<?php

namespace App\Domain\Documents\Scanning;

use RuntimeException;

/** The scanner cannot be used now, or its answers cannot be trusted. Files keep waiting. */
class ScannerUnavailable extends RuntimeException {}
