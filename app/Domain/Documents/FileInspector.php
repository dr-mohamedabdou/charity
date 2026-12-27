<?php

namespace App\Domain\Documents;

/**
 * Finds out what a file is from its bytes, and refuses what is not allowed, incomplete or cannot be scanned. It
 * never unpacks anything, so a small file that unpacks to a huge one does no harm here.
 */
class FileInspector
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    private const MAX_PIXELS = 100_000_000;

    private const EXTENSIONS = ['application/pdf' => ['pdf'], 'image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png']];

    /**
     * What the browser says about the type is not even asked for.
     *
     * @return string The MIME type.
     *
     * @throws FileRefused
     */
    public function inspect(string $bytes, string $name): string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new FileRefused('The file must have between 1 byte and 10 MB.');
        }

        $type = match (true) {
            str_starts_with($bytes, '%PDF-') => 'application/pdf',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            default => throw new FileRefused('Only PDF, JPEG and PNG files are accepted. Save photos of an iPhone as JPEG first.'),
        };

        if (! in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EXTENSIONS[$type], true)) {
            throw new FileRefused('The ending of the name does not fit what the file is.');
        }

        match ($type) {
            'application/pdf' => $this->checkPdf($bytes),
            'image/jpeg' => $this->checkPixels($this->jpegSize($bytes)),
            'image/png' => $this->checkPixels($this->pngSize($bytes)),
        };

        return $type;
    }

    private function checkPdf(string $bytes): void
    {
        $end = substr($bytes, -1024);

        if (! str_contains($end, '%%EOF') || ! str_contains($end, 'startxref')) {
            throw new FileRefused('The PDF is incomplete or damaged.');
        }

        // Also without a password to open it: the scanner may see only encrypted parts and still find nothing. Letters may be written as "#45".
        $names = preg_replace_callback('/#([0-9a-f]{2})/i', fn (array $code) => chr(hexdec($code[1])), $bytes);

        if (preg_match('~/Encrypt(?![A-Za-z0-9])~', $names) !== 0) {
            throw new FileRefused('The PDF is protected. Save it without a password or restrictions first.');
        }
    }

    /** @param array{int, int}|null $size */
    private function checkPixels(?array $size): void
    {
        if ($size === null || min($size) < 1) {
            throw new FileRefused('The image is incomplete or damaged.');
        }

        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            throw new FileRefused('The image has too many pixels. Make it smaller first.');
        }
    }

    /** Follows the parts of the file to its end. @return array{int, int}|null */
    private function jpegSize(string $bytes): ?array
    {
        $size = null;
        $hasData = false;

        for ($at = 2, $length = strlen($bytes); $at + 1 < $length;) {
            if ($bytes[$at] !== "\xFF") {
                return null;
            }

            $marker = ord($bytes[$at + 1]);

            if ($marker === 0xFF) {
                $at++;

                continue;
            }

            // The end. Phones add more after it.
            if ($marker === 0xD9) {
                return $hasData ? $size : null;
            }

            $part = $at + 4 <= $length ? unpack('n', $bytes, $at + 2)[1] : 0;

            if ($part < 2 || $at + 2 + $part > $length) {
                return null;
            }

            // The sizes are in these, except three numbers that mean something else.
            if ($marker >= 0xC0 && $marker <= 0xCF && ! in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                // Two sizes: programs could disagree about which one counts.
                if ($part < 8 || $size !== null) {
                    return null;
                }

                ['h' => $height, 'w' => $width] = unpack('nh/nw', $bytes, $at + 5);
                $size = [$width, $height];
            }

            $at += 2 + $part;

            // The picture itself has no length, and goes on until the next marker.
            if ($marker === 0xDA) {
                if (preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $next, PREG_OFFSET_CAPTURE, $at) !== 1) {
                    return null;
                }

                $at = $next[0][1];
                $hasData = true;
            }
        }

        return null;
    }

    /** Every part has a checksum. Some programs leave something after the last. @return array{int, int}|null */
    private function pngSize(string $bytes): ?array
    {
        $size = null;
        $hasData = false;

        for ($at = 8, $length = strlen($bytes); $at + 12 <= $length;) {
            ['length' => $part, 'type' => $type] = unpack('Nlength/a4type', $bytes, $at);

            if ($at + 12 + $part > $length || unpack('N', $bytes, $at + 8 + $part)[1] !== crc32(substr($bytes, $at + 4, 4 + $part))) {
                return null;
            }

            if (($size === null) !== ($type === 'IHDR') || ($type === 'IHDR' && $part !== 13)) {
                return null;
            }

            if ($type === 'IHDR') {
                $size = array_values(unpack('N2', $bytes, $at + 8));
            }

            $hasData = $hasData || $type === 'IDAT';
            $at += 12 + $part;

            if ($type === 'IEND') {
                return $hasData ? $size : null;
            }
        }

        return null;
    }
}
