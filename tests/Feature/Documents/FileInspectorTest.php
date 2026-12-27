<?php

namespace Tests\Feature\Documents;

use App\Domain\Documents\FileInspector;
use App\Domain\Documents\FileRefused;
use PHPUnit\Framework\TestCase;

class FileInspectorTest extends TestCase
{
    use InventedFiles;

    public function test_allowed_files_are_recognized_by_their_content(): void
    {
        foreach ([
            ['application/pdf', $this->pdf(), 'receipt.pdf'], ['application/pdf', $this->pdf(), 'إيصال.PDF'], ['image/png', $this->png(), 'x.png'],
            ['image/jpeg', $this->jpeg(), 'x.jpg'], ['image/jpeg', $this->jpeg(), 'x.JPEG'],
            // As phones make them: something after the end, and filling before a marker.
            ['image/jpeg', $this->jpeg().'more', 'x.jpg'], ['image/png', $this->png().'more', 'x.png'], ['image/jpeg', str_replace("\xFF\xC0", "\xFF\xFF\xC0", $this->jpeg()), 'x.jpg'],
            // Words that only look like it.
            ['application/pdf', $this->pdf('/EncryptMetadata2 (Encrypt)'), 'x.pdf'], ['image/png', $this->png(10000, 10000), 'x.png'],
        ] as [$type, $bytes, $name]) {
            $this->assertSame($type, (new FileInspector)->inspect($bytes, $name), $name);
        }
        $filled = $this->pdf(str_repeat('x', FileInspector::MAX_BYTES - strlen($this->pdf())));
        $this->assertSame('application/pdf', (new FileInspector)->inspect($filled, 'x.pdf'));
        $this->assertRefused('10 MB', $filled.' ', 'x.pdf');
        $this->assertRefused('10 MB', '', 'x.pdf');
    }

    public function test_other_and_disguised_files_are_refused(): void
    {
        foreach (['<html></html>', 'MZ program', "PK\x03\x04", '<svg xmlns="http://www.w3.org/2000/svg"/>', 'GIF89a', "\n".$this->pdf(), "\0\0\0\x18ftypheic", $this->eicar()] as $bytes) {
            $this->assertRefused('Only PDF', $bytes, 'x.pdf');
        }
        foreach (['x.png', 'x.php', 'x.pdf.exe', 'x', 'pdf', 'x.pdf '] as $name) {
            $this->assertRefused('ending', $this->pdf(), $name);
        }
        $this->assertRefused('ending', $this->png(), 'x.jpg');
        $this->assertRefused('ending', $this->jpeg(), 'x.png');
    }

    public function test_protected_and_incomplete_pdfs_are_refused(): void
    {
        foreach (['<</Encrypt 5 0 R>>', '<</Encrypt<</V 1>>>>', "/Encrypt\n5 0 R", '/#45ncrypt 5 0 R', '/Encr#79pt 5 0 R'] as $extra) {
            $this->assertRefused('protected', $this->pdf($extra), 'x.pdf');
        }
        $this->assertRefused('protected', file_get_contents(dirname(__DIR__, 3).'/app/Domain/Documents/Scanning/encrypted-sample.pdf'), 'x.pdf');
        $this->assertRefused('incomplete', substr($this->pdf(), 0, -8), 'x.pdf');
        $this->assertRefused('incomplete', str_replace('startxref', '', $this->pdf()), 'x.pdf');
        $this->assertRefused('incomplete', $this->pdf().str_repeat(' ', 2000), 'x.pdf');
    }

    public function test_damaged_and_oversized_images_are_refused(): void
    {
        $png = $this->png();
        $start = substr($png, 0, 33);
        $damaged = [substr($png, 0, -1), substr_replace($png, 'X', 20, 1), $this->png(0), $start.$this->pngPart('IEND', ''), $start, substr($png, 0, 8),
            $start.substr($start, 8).substr($png, 33), substr($png, 0, 8).substr($png, 33), substr($png, 0, 8).$this->pngPart('IHDR', 'short').substr($png, 33)];
        foreach ($damaged as $i => $bytes) {
            $this->assertRefused('damaged', $bytes, 'x.png', "PNG {$i}");
        }

        $jpeg = $this->jpeg();
        for ($length = 3; $length < strlen($jpeg); $length++) {
            $this->assertRefused('damaged', substr($jpeg, 0, $length), 'x.jpg', "JPEG of {$length}");
        }
        foreach ([str_replace("\xFF\xDA", substr($this->jpeg(9, 9), 20, 13)."\xFF\xDA", $jpeg), $this->jpeg(0), $this->jpeg(1, 0), "\xFF\xD8".$this->jpegPart(0xE0, 'x')."\xFF\xD9", str_replace("\xFF\xC0", "\xFF\xC4", $jpeg), str_replace("\xFF\xC0", 'xx', $jpeg),
            "\xFF\xD8".$this->jpegPart(0xC0, 'x').$this->jpegPart(0xDA, '')."\xFF\xD9", "\xFF\xD8".$this->jpegPart(0xC0, "\x08\0\x01\0\x01\x01")."\xFF\xD9"] as $i => $bytes) {
            $this->assertRefused('damaged', $bytes, 'x.jpg', "JPEG {$i}");
        }

        $this->assertRefused('pixels', $this->png(10001, 10000), 'x.png');
        $this->assertRefused('pixels', $this->png(0xFFFFFFFF, 0xFFFFFFFF), 'x.png');
        $this->assertRefused('pixels', $this->jpeg(60000, 60000), 'x.jpg');
    }

    private function assertRefused(string $reason, string $bytes, string $name, string $message = ''): void
    {
        try {
            (new FileInspector)->inspect($bytes, $name);
        } catch (FileRefused $e) {
            $this->assertStringContainsString($reason, $e->getMessage(), $message);

            return;
        }
        $this->fail("Accepted {$name}. {$message}");
    }
}
