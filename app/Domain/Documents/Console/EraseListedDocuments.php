<?php

namespace App\Domain\Documents\Console;

use App\Domain\Documents\DeletionList;
use App\Domain\Documents\DocumentEraser;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use RuntimeException;

/** Otherwise, going back to a backup would bring back what people had deleted for good. */
class EraseListedDocuments extends Command
{
    protected $signature = 'documents:delete-again {--confirm= : The code that was shown: delete exactly these for good. Without it, they are only shown}';

    protected $description = 'After a restore: delete everything on the list of deleted documents once more (needs the scanner\'s database connection)';

    public function handle(DocumentEraser $eraser, DeletionList $list): int
    {
        if (! $list->exists()) {
            $this->error('There is no list of deleted documents. If any was ever deleted, bring the list back first. See DOCUMENTS_DELETION_LIST in docs/documents.md.');

            return self::FAILURE;
        }

        ['listed' => $listed, 'back' => $back, 'code' => $code] = $eraser->broughtBack();
        $count = count($back);

        if ($count > 0 && (string) $this->option('confirm') !== $code) {
            array_map(fn (array $document) => $this->line('would be deleted: '.implode('/', $document)), $back);
            $this->error("On the list: {$listed}. Nothing was deleted. {$count} of them came back. If the list is the right one, delete them for good with --confirm={$code}.");

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($back as $document) {
            try {
                $eraser->eraseAgain(...$document);
            } catch (QueryException $e) {
                throw $e;
            } catch (RuntimeException $e) {
                // The others must not wait for that.
                $failed++;
                $this->error('not deleted: '.implode('/', $document).'. '.$e->getMessage());
            }
        }

        $this->info("On the list: {$listed}. Deleted again: ".($count - $failed).'.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
