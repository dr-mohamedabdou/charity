<?php

namespace Tests\Feature\Documents;

use App\Domain\Documents\DocumentKeyUnavailable;
use App\Domain\Documents\DocumentStore;
use App\Domain\Documents\DocumentUnreadable;
use Closure;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/** The encrypted files themselves. All contents are invented. */
class DocumentStoreTest extends TestCase
{
    private const CONTENTS = "%PDF-1.7 Invented receipt \0\xff";

    private string $tenant;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(DocumentStore::DISK);
        [$this->tenant, $this->id] = [(string) Str::uuid(), (string) Str::uuid()];
        config(['documents.key' => $this->key('first'), 'documents.previous_keys' => '']);
    }

    public function test_a_file_comes_back_as_it_was_and_is_unreadable_on_the_disk(): void
    {
        $saved = $this->store()->write($this->tenant, $this->id, self::CONTENTS);
        $this->assertSame(['storage' => 'documents', 'encryption_key' => 'first', 'sha256' => hash('sha256', self::CONTENTS), 'size_bytes' => strlen(self::CONTENTS)], $saved);
        $this->assertSame(self::CONTENTS, $this->read());

        $this->assertStringNotContainsString('Invented', $this->bytes());
        $this->assertSame([0600, 0700], [fileperms($this->path()) & 0777, fileperms(dirname($this->path())) & 0777]);

        // The same content looks different each time.
        $other = (string) Str::uuid();
        $this->store()->write($this->tenant, $other, self::CONTENTS);
        $this->assertNotSame(substr($this->bytes(), 32), substr($this->bytes($other), 32));
    }

    public function test_a_file_is_never_overwritten(): void
    {
        $this->store()->write($this->tenant, $this->id, self::CONTENTS);
        $this->assertFails(RuntimeException::class, fn () => $this->store()->write($this->tenant, $this->id, 'other'));
        $this->assertSame(self::CONTENTS, $this->read());
    }

    public function test_changed_exchanged_and_missing_files_are_refused(): void
    {
        $this->store()->write($this->tenant, $this->id, self::CONTENTS);
        $original = $this->bytes();

        foreach ([0, 5, 20, 33] as $position) {
            $changed = $original;
            $changed[$position] = chr(ord($changed[$position]) ^ 1);
            file_put_contents($this->path(), $changed);
            $this->assertUnreadable();
        }
        foreach (['', 'CDF1', substr($original, 0, -1)] as $cut) {
            file_put_contents($this->path(), $cut);
            $this->assertUnreadable();
        }

        // A file of another document, even with the same content, or in another tenant's place.
        [$other, $elsewhere] = [(string) Str::uuid(), (string) Str::uuid()];
        $this->store()->write($this->tenant, $other, self::CONTENTS);
        file_put_contents($this->path(), $this->bytes($other));
        $this->assertUnreadable();
        $this->store()->write($elsewhere, $this->id, self::CONTENTS);
        file_put_contents($this->path(), Storage::disk('documents')->get("{$elsewhere}/{$this->id}"));
        $this->assertUnreadable();

        // Another than the record names.
        file_put_contents($this->path(), $original);
        $this->assertFails(DocumentUnreadable::class, fn () => $this->read(sha256: hash('sha256', 'other')));
        $this->assertSame(self::CONTENTS, $this->read());

        unlink($this->path());
        $this->assertUnreadable();
    }

    public function test_older_files_stay_readable_after_the_key_is_changed(): void
    {
        $first = config('documents.key');
        $this->store()->write($this->tenant, $this->id, self::CONTENTS);
        config(['documents.key' => $this->key('second'), 'documents.previous_keys' => "{$this->key('zero')}, {$first}"]);
        $this->assertSame(self::CONTENTS, $this->read());
        $this->assertSame('second', $this->store()->write($this->tenant, (string) Str::uuid(), 'x')['encryption_key']);

        // A missing or wrong key is told apart from a damaged file.
        config(['documents.previous_keys' => $this->key('first')]);
        $this->assertFails(DocumentKeyUnavailable::class, fn () => $this->read());
        $this->assertFails(DocumentKeyUnavailable::class, fn () => $this->store()->ensureUsable());
        config(['documents.previous_keys' => '']);
        $this->assertFails(DocumentKeyUnavailable::class, fn () => $this->read());
        $this->store()->ensureUsable();
    }

    public function test_the_name_of_a_key_is_not_used_for_another_one(): void
    {
        $key = config('documents.key');
        $this->store()->write($this->tenant, $this->id, self::CONTENTS);
        config(['documents.key' => $this->key('first')]);
        $this->assertStringContainsString('new name', $this->assertFails(DocumentKeyUnavailable::class, fn () => $this->store()->write($this->tenant, (string) Str::uuid(), 'x')));
        config(['documents.key' => $key]);
        $this->assertSame(self::CONTENTS, $this->read());

        // What is kept for that does not contain the key.
        $kept = Storage::disk('documents')->get('.key-first');
        $this->assertStringNotContainsString(Str::after($key, ':'), $kept);
        $this->assertStringNotContainsString(bin2hex(base64_decode(Str::after($key, ':'))), $kept);
        $this->assertSame(['.key-first', "{$this->tenant}/{$this->id}"], Storage::disk('documents')->allFiles());
    }

    public function test_a_full_disk_leaves_no_part_of_a_file(): void
    {
        $this->store()->write($this->tenant, $this->id, 'x');
        // As with a full disk, only part of it can be written.
        $handler = pcntl_signal_get_handler(SIGXFSZ);
        pcntl_signal(SIGXFSZ, SIG_IGN);
        posix_setrlimit(POSIX_RLIMIT_FSIZE, 20000, -1);
        try {
            $this->assertFails(RuntimeException::class, fn () => $this->store()->write($this->tenant, (string) Str::uuid(), str_repeat('x', 100000)));
        } finally {
            posix_setrlimit(POSIX_RLIMIT_FSIZE, -1, -1);
            pcntl_signal(SIGXFSZ, $handler);
        }
        $this->assertSame([$this->id], array_map(basename(...), Storage::disk('documents')->allFiles($this->tenant)));
    }

    public function test_a_file_that_cannot_be_opened_is_unreadable_and_no_crash(): void
    {
        $this->store()->write($this->tenant, $this->id, self::CONTENTS);
        Storage::disk('documents')->delete('.key-first');
        // Permissions would not stop root, but a limit does. Loaded before, because classes are files, too.
        class_exists(DocumentUnreadable::class);
        $store = $this->store();
        $limit = posix_getrlimit(POSIX_RLIMIT_NOFILE);
        $hard = $limit[1] === 'unlimited' ? -1 : (int) $limit[1];
        $this->assertTrue(posix_setrlimit(POSIX_RLIMIT_NOFILE, 0, $hard));
        try {
            $store->read($this->tenant, $this->id, 'first', hash('sha256', self::CONTENTS));
            $result = null;
        } catch (Throwable $e) {
            $result = $e::class;
        } finally {
            posix_setrlimit(POSIX_RLIMIT_NOFILE, (int) $limit[0], $hard);
        }
        $this->assertSame(DocumentUnreadable::class, $result);
    }

    public function test_a_folder_that_cannot_be_used_is_noticed(): void
    {
        $this->store()->ensureUsable();
        config(['documents.key' => '']);
        $this->assertFails(RuntimeException::class, fn () => $this->store()->ensureUsable());
        config(['documents.key' => $this->key('first')]);
        // As if the disk was not mounted. It is not created by looking.
        rmdir(Storage::disk('documents')->path(''));
        $this->assertFails(RuntimeException::class, fn () => $this->store()->ensureUsable());
        $this->assertDirectoryDoesNotExist(Storage::disk('documents')->path(''));
    }

    public function test_nothing_is_written_without_a_proper_key(): void
    {
        $valid = $this->key('first');
        foreach (['', 'first', 'first:', 'first:not-base64!', 'first:'.base64_encode(str_repeat('k', 16)), ':'.Str::after($valid, ':'), "{$valid},{$this->key('second')}", "{$valid},{$valid}"] as $key) {
            config(['documents.key' => $key]);
            $message = $this->assertFails(RuntimeException::class, fn () => $this->store()->write($this->tenant, $this->id, self::CONTENTS));
            $this->assertStringNotContainsString(Str::after($valid, ':'), $message);
        }
        $this->assertSame([], Storage::disk('documents')->allFiles());
    }

    public function test_only_ids_name_files(): void
    {
        foreach ([['../x', $this->id], [$this->tenant, '../../x'], [$this->tenant, ''], [$this->tenant, "{$this->id}\n"]] as [$tenant, $id]) {
            $this->assertFails(RuntimeException::class, fn () => $this->store()->write($tenant, $id, 'x'));
            $this->assertFails(RuntimeException::class, fn () => $this->store()->read($tenant, $id, 'first', hash('sha256', 'x')));
        }
    }

    public function test_no_address_leads_to_the_files(): void
    {
        $disk = (require config_path('filesystems.php'))['disks']['documents'];
        $this->assertFalse($disk['serve']);
        $this->assertStringStartsNotWith(public_path(), $disk['root']);
        // Nor does the folder of another disk contain them.
        foreach ((require config_path('filesystems.php'))['disks'] as $name => $other) {
            if ($name !== 'documents' && isset($other['root'])) {
                $this->assertStringStartsNotWith("{$other['root']}/", "{$disk['root']}/", $name);
            }
        }
        $this->assertFalse(Route::has('storage.documents'));
    }

    private function store(): DocumentStore
    {
        return $this->app->make(DocumentStore::class);
    }

    private function read(?string $sha256 = null): string
    {
        return $this->store()->read($this->tenant, $this->id, 'first', $sha256 ?? hash('sha256', self::CONTENTS));
    }

    private function key(string $name): string
    {
        return "{$name}:".base64_encode(random_bytes(32));
    }

    private function path(?string $id = null): string
    {
        return Storage::disk('documents')->path("{$this->tenant}/".($id ?? $this->id));
    }

    private function bytes(?string $id = null): string
    {
        return file_get_contents($this->path($id));
    }

    private function assertUnreadable(): void
    {
        $this->assertFails(DocumentUnreadable::class, fn () => $this->read());
    }

    private function assertFails(string $class, Closure $callback): string
    {
        try {
            $callback();
        } catch (RuntimeException $e) {
            $this->assertInstanceOf($class, $e);

            return $e->getMessage();
        }

        $this->fail('Expected an exception.');
    }
}
