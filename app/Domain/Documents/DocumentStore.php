<?php

namespace App\Domain\Documents;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Keeps the bytes of documents, encrypted, on a private disk that no address leads to. It checks nobody's rights.
 *
 * A file: "CDF1", 12 random bytes, a 16-byte tag, and the content in AES-256-GCM. The tag also covers the tenant,
 * document and key, so a file put in the place of another cannot be read.
 */
class DocumentStore
{
    /** Saved with each document, so that files can move elsewhere one by one. */
    public const DISK = 'documents';

    private const FORMAT = 'CDF1';

    private const CIPHER = 'aes-256-gcm';

    /** Of a file whose record was seen. New ones have 0600. */
    private const HAD_RECORD = 0400;

    /**
     * Writes a new file and never over another. Call it before saving the record, so that no record lacks its file.
     *
     * @return array{storage: string, encryption_key: string, sha256: string, size_bytes: int}
     */
    public function write(string $tenantId, string $documentId, string $contents): array
    {
        [$name, $key] = $this->currentKey();
        $this->rememberKey($name, $key);
        $nonce = random_bytes(12);
        $encrypted = openssl_encrypt($contents, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, $this->label($tenantId, $documentId, $name));

        if ($encrypted === false) {
            throw new RuntimeException('The document could not be encrypted.');
        }

        $this->save($this->path($tenantId, $documentId), self::FORMAT.$nonce.$tag.$encrypted);

        return ['storage' => self::DISK, 'encryption_key' => $name, 'sha256' => hash('sha256', $contents), 'size_bytes' => strlen($contents)];
    }

    /** The bytes exactly as uploaded, or an exception. */
    public function read(string $tenantId, string $documentId, string $keyName, string $sha256): string
    {
        $key = $this->keys()[$keyName] ?? throw new DocumentKeyUnavailable("The key \"{$keyName}\" is not available.");

        // It is written before the first file. Without it, the folder is not the one with the files, or was not restored completely.
        if (! is_file($this->fingerprintPath($keyName))) {
            throw new DocumentKeyUnavailable("The folder for documents lacks the file .key-{$keyName}. Is its disk mounted, and was it restored with its hidden files?");
        }

        $this->ensureSameKey($keyName, $key);
        $file = @file_get_contents($this->path($tenantId, $documentId));

        if ($file === false) {
            throw new DocumentUnreadable("The file of document {$documentId} is missing, or cannot be read by this user.");
        }

        $contents = str_starts_with($file, self::FORMAT) && strlen($file) >= 32
            ? openssl_decrypt(substr($file, 32), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($file, 4, 12), substr($file, 16, 16), $this->label($tenantId, $documentId, $keyName))
            : false;

        if ($contents === false || ! hash_equals($sha256, hash('sha256', $contents))) {
            throw new DocumentUnreadable("The file of document {$documentId} was changed or damaged.");
        }

        return $contents;
    }

    /** Also one that was set aside. Whether this deleted a file. */
    public function delete(string $tenantId, string $documentId): bool
    {
        $deleted = count(array_filter($this->paths($tenantId, $documentId), $this->unlink(...)));

        // If another program was faster, it is gone all the same.
        if (! $this->isGone($tenantId, $documentId)) {
            throw new RuntimeException("The file of document {$documentId} could not be deleted.");
        }

        return $deleted > 0;
    }

    protected function unlink(string $path): bool
    {
        return @unlink($path);
    }

    /** Not even set aside. */
    public function isGone(string $tenantId, string $documentId): bool
    {
        return $this->paths($tenantId, $documentId) === [];
    }

    /** Refuses settings with which every file would fail. */
    public function ensureUsable(): void
    {
        $root = Storage::disk(self::DISK)->path('');

        // Not created here: a disk that is not mounted looks like this.
        if (! is_readable($root) || ! is_writable($root)) {
            throw new RuntimeException('The folder for documents does not exist, or this user cannot use it.');
        }

        $this->currentKey();

        foreach ($this->keys() as $name => $key) {
            $this->ensureSameKey($name, $key);
        }
    }

    public function exists(string $tenantId, string $documentId): bool
    {
        return is_file($this->path($tenantId, $documentId));
    }

    /**
     * Marks the file as one that has a record, by its permissions. Should the record be gone one day, then the
     * database is an older one, and the file is no leftover.
     */
    public function markRecorded(string $tenantId, string $documentId, bool $isRecorded = true): void
    {
        @chmod($this->path($tenantId, $documentId), $isRecorded ? self::HAD_RECORD : 0600);
    }

    public function hadRecord(string $tenantId, string $documentId): bool
    {
        return (fileperms($this->path($tenantId, $documentId)) & 0777) === self::HAD_RECORD;
    }

    /** Out of the way, but not deleted yet. */
    public function setAside(string $tenantId, string $documentId): void
    {
        $path = $this->path($tenantId, $documentId);
        $target = $this->pathAside($tenantId, $documentId);
        $this->ensureFolder(dirname($target));

        // The time tells when it was set aside.
        if (! @touch($path) || ! @rename($path, $target)) {
            throw new RuntimeException("The file of document {$documentId} could not be set aside.");
        }
    }

    /** @return int How many of those set aside before this time were deleted. */
    public function deleteSetAside(int $timestamp): int
    {
        $old = array_filter(glob($this->root().'/.set-aside/*/*') ?: [], fn (string $path) => is_file($path) && filemtime($path) < $timestamp);

        return count(array_filter($old, fn (string $path) => @unlink($path)));
    }

    /** PostgreSQL may share the disk, and must never run out of room because of documents. */
    public function hasRoom(int $bytes): bool
    {
        $root = $this->root();

        return (disk_total_space($root) - disk_free_space($root) + $bytes) / disk_total_space($root) <= config('documents.max_disk_usage') / 100;
    }

    /** @return list<array{string, string}> Tenant and document of each file last changed before this time. */
    public function filesOlderThan(int $timestamp): array
    {
        $files = [];

        foreach (glob($this->root().'/*/*') ?: [] as $path) {
            [$tenant, $document] = [basename(dirname($path)), basename($path)];

            if (Str::isUuid($tenant) && Str::isUuid($document) && is_file($path) && filemtime($path) < $timestamp) {
                $files[] = [$tenant, $document];
            }
        }

        return $files;
    }

    public function rememberDatabase(string $identity): void
    {
        file_put_contents($this->root().'/.database', $identity, LOCK_EX);
    }

    public function rememberedDatabase(): ?string
    {
        $path = $this->root().'/.database';

        return is_file($path) ? file_get_contents($path) : null;
    }

    private function root(): string
    {
        $root = Storage::disk(self::DISK)->path('');
        $this->ensureFolder($root);

        return rtrim($root, '/');
    }

    private function ensureFolder(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The folder for documents cannot be created.');
        }
    }

    /** Whole and on the disk itself before it returns: the record that follows would survive a power failure, so the file must too. */
    private function save(string $path, string $bytes): void
    {
        $this->ensureFolder(dirname($path));

        // "x" fails if there is a file already.
        $file = @fopen($path, 'xb');

        if ($file === false) {
            throw new RuntimeException('The document cannot be written, or exists already.');
        }

        // Laravel would turn the warning about a full disk into an exception, and the rest of the file would stay.
        $isSaved = @chmod($path, 0600) && @fwrite($file, $bytes) === strlen($bytes) && @fsync($file);

        if (! (@fclose($file) && $isSaved)) {
            @unlink($path);

            throw new RuntimeException('The document could not be written completely.');
        }
    }

    private function path(string $tenantId, string $documentId): string
    {
        // Anything else could lead out of the folder.
        if (! Str::isUuid($tenantId) || ! Str::isUuid($documentId)) {
            throw new RuntimeException('Documents are stored by ID only.');
        }

        return Storage::disk(self::DISK)->path(strtolower("{$tenantId}/{$documentId}"));
    }

    private function paths(string $tenantId, string $documentId): array
    {
        // PHP remembers that a file was there, also after another program deleted it.
        clearstatcache();

        return array_filter([$this->path($tenantId, $documentId), $this->pathAside($tenantId, $documentId)], is_file(...));
    }

    private function pathAside(string $tenantId, string $documentId): string
    {
        return Storage::disk(self::DISK)->path(strtolower(".set-aside/{$tenantId}/{$documentId}"));
    }

    private function label(string $tenantId, string $documentId, string $keyName): string
    {
        return strtolower("{$tenantId}/{$documentId}")."/{$keyName}";
    }

    /** Leaves a fingerprint of the key beside the files, so that nobody uses its name for another one. */
    private function rememberKey(string $name, string $key): void
    {
        $path = $this->fingerprintPath($name);

        if (! is_file($path)) {
            // Whole or not at all, also if two do it at the same time.
            $new = $path.'.'.bin2hex(random_bytes(8));

            if (@file_put_contents($new, $this->fingerprint($key)) !== 64) {
                @unlink($new);

                throw new RuntimeException('The folder for documents cannot be written to.');
            }

            @link($new, $path);
            unlink($new);
        }

        $this->ensureSameKey($name, $key);
    }

    private function ensureSameKey(string $name, string $key): void
    {
        $path = $this->fingerprintPath($name);

        if (! is_file($path)) {
            return;
        }

        $fingerprint = @file_get_contents($path);

        if ($fingerprint === false) {
            throw new DocumentKeyUnavailable("The file .key-{$name} in the folder for documents cannot be read by this user.");
        }

        if (! hash_equals($fingerprint, $this->fingerprint($key))) {
            throw new DocumentKeyUnavailable("The key \"{$name}\" is not the one that encrypted earlier files. A new key needs a new name.");
        }
    }

    private function fingerprintPath(string $name): string
    {
        return $this->root()."/.key-{$name}";
    }

    /** Does not help to find the key, which is random. */
    private function fingerprint(string $key): string
    {
        return hash_hmac('sha256', 'fingerprint of a key for documents', $key);
    }

    /** @return array{string, string} */
    private function currentKey(): array
    {
        $keys = $this->parse((string) config('documents.key'));

        if (count($keys) !== 1) {
            throw new RuntimeException('DOCUMENTS_KEY must hold one key. See docs/documents.md.');
        }

        return [array_key_first($keys), reset($keys)];
    }

    /** @return array<string, string> */
    private function keys(): array
    {
        return $this->parse((string) config('documents.key')) + $this->parse((string) config('documents.previous_keys'));
    }

    /** @return array<string, string> Keys by name. The message never contains a key. */
    private function parse(string $list): array
    {
        $keys = [];

        foreach (array_filter(array_map(trim(...), explode(',', $list))) as $entry) {
            [$name, $key] = [...explode(':', $entry, 2), ''];
            $key = base64_decode($key, true);

            if (! preg_match('/^[\w-]{1,50}$/D', $name) || $key === false || strlen($key) !== 32 || isset($keys[$name])) {
                throw new RuntimeException('A key for documents is not valid: each needs its own name and 32 bytes in base64.');
            }

            $keys[$name] = $key;
        }

        return $keys;
    }
}
