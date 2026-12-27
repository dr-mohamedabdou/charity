<?php

namespace App\Domain\Documents;

use RuntimeException;

/** An uploaded file is not acceptable. The message is for the person who sent it. */
class FileRefused extends RuntimeException {}
