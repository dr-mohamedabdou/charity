<?php

namespace Tests\Feature\Documents;

use Illuminate\Support\Facades\DB;

/** Small files without any real content. */
trait InventedFiles
{
    protected function pdf(string $extra = ''): string
    {
        return "%PDF-1.4\n1 0 obj\n<</Type/Catalog>>\nendobj\n{$extra}\ntrailer<</Root 1 0 R>>\nstartxref\n9\n%%EOF\n";
    }

    protected function png(int $width = 1, int $height = 1): string
    {
        return "\x89PNG\r\n\x1A\n".$this->pngPart('IHDR', pack('NN', $width, $height)."\x08\0\0\0\0").$this->pngPart('IDAT', gzcompress("\0\0")).$this->pngPart('IEND', '');
    }

    protected function pngPart(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    protected function jpeg(int $width = 1, int $height = 1): string
    {
        return "\xFF\xD8".$this->jpegPart(0xE0, "JFIF\0\x01\x01\0\0\x01\0\x01\0\0").$this->jpegPart(0xC0, "\x08".pack('nn', $height, $width)."\x01\x01\x11\0")
            .$this->jpegPart(0xDA, "\x01\x01\0\0\x3F\0")."data\xFF\0data\xFF\xD0data\xFF\xD9";
    }

    protected function jpegPart(int $marker, string $data): string
    {
        return "\xFF".chr($marker).pack('n', strlen($data) + 2).$data;
    }

    /** Takes away what later migrations built on these tables, so that an earlier one can be tried by itself. */
    protected function dropWhatCameLater(): void
    {
        $this->dropKeeping();
        DB::unprepared('DROP TRIGGER financial_transactions_evidence ON financial_transactions; DROP VIEW financial_transaction_requirements, document_evidence;
            DROP TABLE financial_evidence_checks, financial_document_rules, financial_document_decisions');
    }

    /** Leaves document_states as it was before anything could be deleted. */
    protected function dropKeeping(): void
    {
        preg_match('/VIEW document_states.*?FROM documents d;/s', file_get_contents(database_path('migrations/2027_01_04_000001_create_document_tables.php')), $view);
        DB::unprepared("CREATE OR REPLACE {$view[0]} DROP VIEW document_keeping, document_erasures_due, financial_document_hold_states;
            DROP TABLE document_erasures, financial_document_periods, financial_document_holds, document_keeping_steps");
    }

    protected function eicar(): string
    {
        return 'X5O!P%@AP[4\PZX54(P^)7CC)7}$'.'EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
    }
}
