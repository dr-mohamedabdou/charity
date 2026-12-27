<?php

namespace App\Domain\Documents\Console;

use App\Domain\Documents\DeletionList;
use App\Domain\Documents\DocumentEraser;
use Illuminate\Console\Command;

/** Otherwise, going back to a backup would bring back what people had deleted for good. */
class EraseListedDocuments extends Command
{
    protected $signature = 'documents:delete-again {--confirm= : Delete exactly this many for good. Without it, they are only shown}';

    protected $description = 'After a restore: delete everything on the list of deleted documents once more (needs the scanner\'s database connection)';

    public function handle(DocumentEraser $eraser, DeletionList $list): int
    {
        if (! $list->exists()) {
            $this->error('There is no list of deleted documents. If any was ever deleted, bring the list back first. See DOCUMENTS_DELETION_LIST in docs/documents.md.');

            return self::FAILURE;
        }

        ['listed' => $listed, 'back' => $back] = $eraser->broughtBack();
        $count = count($back);

        if ($count > 0 && (string) $this->option('confirm') !== (string) $count) {
            array_map(fn (array $document) => $this->line('would be deleted: '.implode('/', $document)), $back);
            $this->error("On the list: {$listed}. Nothing was deleted. {$count} of them came back. If the list is the right one, delete them for good with --confirm={$count}.");

            return self::FAILURE;
        }

        array_map(fn (array $document) => $eraser->eraseAgain(...$document), $back);
        $this->info("On the list: {$listed}. Deleted again: {$count}.");

        return self::SUCCESS;
    }
}
