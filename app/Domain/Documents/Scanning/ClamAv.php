<?php

namespace App\Domain\Documents\Scanning;

use Carbon\CarbonImmutable;

/** Talks to ClamAV's daemon over its local socket, so that files never leave the server. */
class ClamAv
{
    /** @param int $seconds To wait for an answer about a file. The daemon itself gives up after two minutes. */
    public function __construct(private readonly int $seconds = 150) {}

    /**
     * Its version and the time of its signatures. Refuses a scanner whose word means nothing.
     *
     * @return array{scanner: string, signatures_at: CarbonImmutable}
     */
    public function ensureTrustworthy(): array
    {
        [$version, $signaturesAt] = $this->version();

        // Refused by PostgreSQL as well. The hour is for scans that take a while.
        if ($signaturesAt === null || $signaturesAt->lt(now()->subDays(3)->addHour())) {
            throw new ScannerUnavailable('The virus signatures are missing or more than 3 days old.');
        }

        foreach ($this->samples() as $name => [$bytes, $expected]) {
            if ($this->scan($bytes)->result !== $expected) {
                throw new ScannerUnavailable("The scanner does not recognize {$name}. See its settings in docs/documents.md.");
            }
        }

        return ['scanner' => $version, 'signatures_at' => $signaturesAt];
    }

    public function scan(string $bytes): ScanResult
    {
        $answer = $this->ask("zINSTREAM\0", $bytes);

        if ($answer === 'stream: OK') {
            return new ScanResult(ScanResult::CLEAN);
        }

        if (preg_match('/^stream: (.+) FOUND$/s', $answer, $found) !== 1) {
            return new ScanResult(ScanResult::FAILED);
        }

        // It ran out of time, perhaps only because the server was busy.
        if ($found[1] === 'Heuristics.Limits.Exceeded.MaxScanTime') {
            return new ScanResult(ScanResult::FAILED);
        }

        // Only reported with the right settings. It says that something was not looked at, not that it is harmful.
        return str_starts_with($found[1], 'Heuristics.Encrypted.') || str_starts_with($found[1], 'Heuristics.Limits.Exceeded')
            ? new ScanResult(ScanResult::UNSCANNABLE)
            : new ScanResult(ScanResult::INFECTED, mb_substr(mb_scrub($found[1]), 0, 200));
    }

    /** @return array{string, ?CarbonImmutable} */
    protected function version(): array
    {
        // "ClamAV 1.5.5/27500/Sun Dec 27 08:00:00 2026". Without official signatures there is only the first part.
        $parts = explode('/', $this->ask("zVERSION\0"), 3);

        if (! str_starts_with($parts[0], 'ClamAV ')) {
            throw new ScannerUnavailable('The scanner did not answer.');
        }

        // In the server's time zone, which may differ from ours by hours but not by days.
        $time = rescue(fn () => CarbonImmutable::createFromFormat('D M d H:i:s Y', preg_replace('/\s+/', ' ', trim($parts[2] ?? '')), 'UTC'), report: false);

        return [mb_substr(implode('/', array_slice($parts, 0, 2)), 0, 100), $time ?: null];
    }

    /** Harmless files that show whether it has signatures, and whether it says so when it could not look inside. */
    private function samples(): array
    {
        return [
            // In two parts, so that a scanner does not take this file for a virus.
            'the EICAR test file' => ['X5O!P%@AP[4\PZX54(P^)7CC)7}$'.'EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*', ScanResult::INFECTED],
            'an encrypted PDF' => [file_get_contents(__DIR__.'/encrypted-sample.pdf'), ScanResult::UNSCANNABLE],
            'a file that unpacks to more than its limit' => [$this->oversizedSample(), ScanResult::UNSCANNABLE],
        ];
    }

    /** A few kilobytes that become 30 MB. Files of up to 10 MB leave room for a limit of 25 MB. */
    private function oversizedSample(): string
    {
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
        $data = '';
        for ($i = 0; $i < 30; $i++) {
            $data .= deflate_add($deflate, str_repeat("\0", 1024 * 1024), $i === 29 ? ZLIB_FINISH : ZLIB_NO_FLUSH);
        }

        return "%PDF-1.4\n1 0 obj\n<</Length ".strlen($data)."/Filter/FlateDecode>>stream\n{$data}\nendstream\nendobj\ntrailer<</Root 1 0 R>>\n%%EOF";
    }

    private function ask(string $command, ?string $bytes = null): string
    {
        $socket = @stream_socket_client('unix://'.config('documents.clamav_socket'), $code, $message, 5);

        if ($socket === false) {
            throw new ScannerUnavailable('The scanner is not running, or its socket cannot be reached.');
        }

        try {
            stream_set_timeout($socket, $bytes === null ? min(10, $this->seconds) : $this->seconds);
            $this->send($socket, $command);

            foreach ($bytes === null ? [] : [...str_split($bytes, 65536), ''] as $part) {
                // It stops listening when it has seen enough, and then says why.
                if (! $this->send($socket, pack('N', strlen($part)).$part)) {
                    break;
                }
            }

            return rtrim((string) stream_get_contents($socket, 4096), "\0\n");
        } finally {
            fclose($socket);
        }
    }

    /** @param resource $socket */
    private function send($socket, string $bytes): bool
    {
        while ($bytes !== '') {
            $sent = @fwrite($socket, $bytes);

            if ($sent === false || $sent === 0) {
                return false;
            }

            $bytes = substr($bytes, $sent);
        }

        return true;
    }
}
