<?php

namespace Tests\Feature\Documents;

use App\Domain\Documents\Scanning\ClamAv;
use App\Domain\Documents\Scanning\ScannerUnavailable;
use App\Domain\Documents\Scanning\ScanResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * With ClamAV itself where it is installed, and one signature: that of the harmless EICAR test file. This shows that
 * the two understand each other, not how much it finds. A replacement gives answers that ClamAV cannot be made to give.
 */
class ClamAvTest extends TestCase
{
    use InventedFiles;

    private string $folder;

    private ?Process $process = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Short, because the path of a socket has at most 107 characters.
        $this->folder = sys_get_temp_dir().'/clam'.bin2hex(random_bytes(4));
        File::makeDirectory($this->folder);
        config(['documents.clamav_socket' => "{$this->folder}/s"]);
    }

    protected function tearDown(): void
    {
        $this->process?->stop(0);
        File::deleteDirectory($this->folder);

        parent::tearDown();
    }

    public function test_clamav_itself_is_understood(): void
    {
        $this->startClamAv();
        $scanner = new ClamAv;
        $this->assertEquals(new ScanResult('clean'), $scanner->scan($this->pdf()));
        $this->assertEquals(new ScanResult('clean'), $scanner->scan($this->pdf(random_bytes(10 * 1024 * 1024))));
        $this->assertSame(['infected', 'Eicar-Test-Signature.UNOFFICIAL'], array_values((array) $scanner->scan($this->eicar())));
        $z = gzcompress($this->eicar());
        $this->assertSame('infected', $scanner->scan($this->pdf("2 0 obj\n<</Type/EmbeddedFile/Filter/FlateDecode/Length ".strlen($z).">>stream\n{$z}\nendstream\nendobj"))->result);
        // Beyond what it accepts. It hangs up, which is no answer about the file.
        $this->assertSame('failed', $scanner->scan(random_bytes(27 * 1024 * 1024))->result);
        $this->assertSame('clean', $scanner->scan('x')->result);

        // One own signature has no date, so it is not trusted, whatever it finds.
        $this->assertUntrusted('signatures', $scanner);
        $this->assertSame('ClamAV', substr($this->dated()->ensureTrustworthy()['scanner'], 0, 6));
    }

    public function test_clamav_with_settings_that_hide_something_is_not_trusted(): void
    {
        foreach (['AlertEncrypted' => 'an encrypted PDF', 'AlertExceedsMax' => 'unpacks to more'] as $setting => $reason) {
            $this->startClamAv([$setting => 'no']);
            $this->assertUntrusted($reason, $this->dated());
            $this->process->stop(0);
            @unlink("{$this->folder}/s");
        }
    }

    public function test_only_recent_signatures_that_find_the_test_file_are_trusted(): void
    {
        $date = fn ($time) => 'ClamAV 1.5.5/27500/'.$time->utc()->format('D M j H:i:s Y');
        $good = $date(now()->subDay());
        $this->startReplacement($good);
        $evidence = (new ClamAv)->ensureTrustworthy();
        $this->assertSame('ClamAV 1.5.5/27500', $evidence['scanner']);
        $this->assertSame(now()->subDay()->utc()->format('Y-m-d H:i'), $evidence['signatures_at']->format('Y-m-d H:i'));

        // As C prints days below ten.
        $this->travelTo('2026-12-05 12:00:00');
        $this->startReplacement('ClamAV 1.5.5/27500/Fri Dec  4 08:00:00 2026');
        $this->assertSame('2026-12-04 08:00:00', (new ClamAv)->ensureTrustworthy()['signatures_at']->format('Y-m-d H:i:s'));
        $this->travelBack();

        foreach ([$date(now()->subDays(3)), $date(now()->subYear()), 'ClamAV 1.5.5', 'ClamAV 1.5.5/27500/nonsense', 'ClamAV 1.5.5/27500/'] as $version) {
            $this->startReplacement($version);
            $this->assertUntrusted('signatures', new ClamAv);
        }
        foreach (['', 'UNKNOWN COMMAND'] as $version) {
            $this->startReplacement($version);
            $this->assertUntrusted('did not answer', new ClamAv);
        }
        $this->startReplacement($good, 'stream: OK');
        $this->assertUntrusted('EICAR', new ClamAv);
    }

    public function test_answers_that_are_not_about_the_file_are_failures(): void
    {
        foreach (['', 'INSTREAM size limit exceeded. ERROR', 'stream: Can\'t allocate memory ERROR', 'stream: OKAY', 'OK', 'x stream: OK'] as $answer) {
            $this->startReplacement('ClamAV 1.5.5', $answer);
            $this->assertEquals(new ScanResult('failed'), (new ClamAv)->scan('x'), $answer);
        }
        foreach (['Heuristics.Encrypted.PDF' => 'unscannable', 'Heuristics.Limits.Exceeded.MaxFileSize' => 'unscannable', 'Heuristics.Limits.Exceeded.MaxScanTime' => 'failed', 'Heuristics.Phishing.Email' => 'infected', 'Win.Heuristics.Encrypted.x' => 'infected'] as $finding => $result) {
            $this->startReplacement('ClamAV 1.5.5', "stream: {$finding} FOUND");
            $this->assertSame($result, (new ClamAv)->scan('x')->result, $finding);
        }
        $this->startReplacement('ClamAV 1.5.5', 'stream: '.str_repeat('x', 300)."\xFF FOUND");
        $this->assertSame(200, mb_strlen((new ClamAv)->scan('x')->finding));

        // It accepts the connection and then does nothing, not even listen.
        $this->startReplacement('ClamAV 1.5.5', 'silence');
        $began = microtime(true);
        $this->assertEquals(new ScanResult('failed'), (new ClamAv(1))->scan(str_repeat('x', 5 * 1024 * 1024)));
        $this->assertLessThan(5, microtime(true) - $began);

        config(['documents.clamav_socket' => "{$this->folder}/none"]);
        $this->assertUntrusted('not running', new ClamAv);
    }

    /** The real scanner, with a date that only official signatures have. */
    private function dated(): ClamAv
    {
        return new class extends ClamAv
        {
            protected function version(): array
            {
                return [parent::version()[0], CarbonImmutable::now()];
            }
        };
    }

    private function assertUntrusted(string $reason, ClamAv $scanner): void
    {
        try {
            $scanner->ensureTrustworthy();
        } catch (ScannerUnavailable $e) {
            $this->assertStringContainsString($reason, $e->getMessage());

            return;
        }
        $this->fail('Trusted.');
    }

    private function startClamAv(array $settings = []): void
    {
        $program = (new ExecutableFinder)->find('clamd', null, ['/usr/sbin']) ?? $this->markTestSkipped('ClamAV is not installed.');
        File::ensureDirectoryExists("{$this->folder}/db");
        // As text, so that no scanner on this machine objects to the file.
        file_put_contents("{$this->folder}/db/test.ndb", 'Eicar-Test-Signature:0:0:'.bin2hex($this->eicar())."\n");
        $settings += ['Foreground' => 'yes', 'LocalSocket' => "{$this->folder}/s", 'DatabaseDirectory' => "{$this->folder}/db", 'StreamMaxLength' => '25M', 'MaxFileSize' => '25M',
            'MaxScanSize' => '100M', 'AlertEncrypted' => 'yes', 'AlertExceedsMax' => 'yes'];
        file_put_contents("{$this->folder}/conf", implode("\n", array_map(fn ($name, $value) => "{$name} {$value}", array_keys($settings), $settings))."\n");
        $this->start([$program, '-c', "{$this->folder}/conf"]);
    }

    /** Answers INSTREAM like ClamAV for the three samples, unless told otherwise. */
    private function startReplacement(string $version, ?string $answer = null): void
    {
        $this->process?->stop(0);
        @unlink("{$this->folder}/s");
        $this->start([PHP_BINARY, '-r', <<<'CODE'
            [, $path, $version, $answer] = $argv;
            $server = stream_socket_server("unix://{$path}");
            while ($client = stream_socket_accept($server, -1)) {
                if ($answer === 'silence') {
                    sleep(8);
                }
                $command = stream_get_line($client, 100, "\0");
                $bytes = '';
                if ($command === 'zINSTREAM') {
                    while ($length = unpack('N', stream_get_contents($client, 4))[1]) {
                        $bytes .= stream_get_contents($client, $length);
                    }
                }
                fwrite($client, ($command === 'zVERSION' ? $version : ($answer !== '-' ? $answer : 'stream: '.match (true) {
                    str_contains($bytes, 'EICAR') => 'Eicar FOUND',
                    str_contains($bytes, '/Encrypt') => 'Heuristics.Encrypted.PDF FOUND',
                    strlen($bytes) > 20000 => 'Heuristics.Limits.Exceeded.MaxFileSize FOUND',
                    default => 'OK',
                }))."\0");
                fclose($client);
            }
            CODE, "{$this->folder}/s", $version, $answer ?? '-']);
    }

    private function start(array $command): void
    {
        $this->process = new Process($command);
        $this->process->start();
        for ($i = 0; $i < 200 && ! @stream_socket_client("unix://{$this->folder}/s", $code, $message, 1); $i++) {
            $this->assertTrue($this->process->isRunning(), $this->process->getErrorOutput().$this->process->getOutput());
            usleep(50000);
        }
    }
}
