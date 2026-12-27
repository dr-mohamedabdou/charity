<?php

namespace App\Domain\Documents\Console;

use App\Domain\Documents\Scanning\ClamAv;
use App\Domain\Documents\Scanning\DocumentScanner;
use App\Domain\Documents\Scanning\ScannerUnavailable;
use Illuminate\Console\Command;

class ScanDocuments extends Command
{
    protected $signature = 'documents:scan
        {--recent : Scan clean files of the last 30 days again (nightly)}
        {--again : Also try files that failed too often}
        {--check : Only check the scanner and its settings}
        {--seconds= : Begin no other file after this time (default 50, with --recent 10800)}';

    protected $description = 'Have uploaded documents scanned for viruses (needs the scanner\'s database connection)';

    public function handle(DocumentScanner $documents, ClamAv $scanner): int
    {
        try {
            if ($this->option('check')) {
                $this->info($scanner->ensureTrustworthy()['scanner'].' works, and its settings are right.');

                return self::SUCCESS;
            }

            $seconds = (int) ($this->option('seconds') ?? ($this->option('recent') ? 10800 : 50));
            $documents->removeUseless();
            $scanned = $this->option('recent') ? $documents->scanRecent($seconds) : $documents->scanWaiting($seconds, (bool) $this->option('again'));
        } catch (ScannerUnavailable $e) {
            $documents->reportUnavailable($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($scanned === null ? 'Another process is scanning already.' : "Scanned: {$scanned}.");

        return self::SUCCESS;
    }
}
