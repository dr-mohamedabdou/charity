<?php

namespace App\Domain\Documents\Console;

use App\Domain\Documents\DeletionList;
use App\Domain\Documents\DocumentEraser;
use Illuminate\Console\Command;

/** Otherwise, going back to a backup would bring back what people had deleted for good. */
class EraseListedDocuments extends Command
{
    protected $signature = 'documents:delete-again';

    protected $description = 'After a restore: delete everything on the list of deleted documents once more (needs the scanner\'s database connection)';

    public function handle(DocumentEraser $eraser, DeletionList $list): int
    {
        if (! $list->exists()) {
            $this->error('There is no list of deleted documents. If any was ever deleted, bring the list back first. See DOCUMENTS_DELETION_LIST in docs/documents.md.');

            return self::FAILURE;
        }

        $counts = $eraser->eraseListed();
        $this->info("On the list: {$counts['listed']}. Files deleted now: {$counts['files']}. Records that did not know it: {$counts['records']}.");

        return self::SUCCESS;
    }
}
