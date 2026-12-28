<?php

namespace App\Domain\Documents;

use RuntimeException;

/** A stored file is missing, damaged, not the one that was uploaded, or its key is not available. */
class DocumentUnreadable extends RuntimeException {}
