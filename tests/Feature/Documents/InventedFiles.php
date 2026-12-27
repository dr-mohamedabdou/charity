<?php

namespace Tests\Feature\Documents;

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

    protected function eicar(): string
    {
        return 'X5O!P%@AP[4\PZX54(P^)7CC)7}$'.'EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
    }
}
