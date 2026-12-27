<?php

namespace App\Domain\Documents\Console;

use App\Domain\Documents\DocumentEraser;
use App\Domain\Documents\Scanning\DocumentScanner;
use App\Domain\Documents\Scanning\ScannerUnavailable;
use Illuminate\Console\Command;
use Throwable;

class ScanDocuments extends Command
{
    protected $signature = 'documents:scan
        {--recent : Scan files of the last 30 days again (nightly)}
        {--again : Also try files that failed too often or could not be scanned, unless they are deleted}
        {--check : Only check the scanner, its settings, the database login, the folder and the keys}
        {--seconds= : Begin no other file after this time (default 50, with --recent 10800)}';

    protected $description = 'Have uploaded documents scanned for viruses, and delete the files whose deletion was decided (needs the scanner\'s database connection)';

    public function handle(DocumentScanner $documents, DocumentEraser $eraser): int
    {
        try {
            if ($this->option('check')) {
                $this->info($documents->check().' works. Its settings, the database login, the folder and the keys are right.');

                return self::SUCCESS;
            }

            $seconds = (int) ($this->option('seconds') ?? ($this->option('recent') ? 10800 : 50));
            $documents->removeUseless();
            // Before scanning, because it must not wait for ClamAV.
            $notErased = $eraser->erase();
            $scanned = $this->option('recent') ? $documents->scanRecent($seconds) : $documents->scanWaiting($seconds, (bool) $this->option('again'));
        } catch (ScannerUnavailable $e) {
            $documents->reportUnavailable($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $documents->reportCrash($e);

            throw $e;
        }

        $this->info($scanned === null ? 'Another process is scanning already.' : "Scanned: {$scanned}.");

        if ($notErased > 0) {
            $this->error("Files that should be deleted and are not: {$notErased}. The security log says why.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
