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

    /**
     * Writes a new file and never over another. Call it before saving the record, so that no record lacks its file.
     *
     * @return array{storage: string, encryption_key: string, sha256: string, size_bytes: int}
     */
    public function write(string $tenantId, string $documentId, string $contents): array
    {
        [$name, $key] = $this->currentKey();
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
        $key = $this->keys()[$keyName] ?? throw new DocumentUnreadable("The key \"{$keyName}\" of document {$documentId} is not available.");
        $path = $this->path($tenantId, $documentId);
        $file = is_file($path) ? file_get_contents($path) : false;

        if ($file === false) {
            throw new DocumentUnreadable("The file of document {$documentId} is missing.");
        }

        $contents = str_starts_with($file, self::FORMAT) && strlen($file) >= 32
            ? openssl_decrypt(substr($file, 32), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($file, 4, 12), substr($file, 16, 16), $this->label($tenantId, $documentId, $keyName))
            : false;

        if ($contents === false || ! hash_equals($sha256, hash('sha256', $contents))) {
            throw new DocumentUnreadable("The file of document {$documentId} was changed or damaged.");
        }

        return $contents;
    }

    /** Whether there was a file. */
    public function delete(string $tenantId, string $documentId): bool
    {
        $path = $this->path($tenantId, $documentId);

        if (! is_file($path)) {
            return false;
        }

        if (! unlink($path)) {
            throw new RuntimeException("The file of document {$documentId} could not be deleted.");
        }

        return true;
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

        $isSaved = chmod($path, 0600) && fwrite($file, $bytes) === strlen($bytes) && fsync($file);

        if (! (fclose($file) && $isSaved)) {
            unlink($path);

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

    private function label(string $tenantId, string $documentId, string $keyName): string
    {
        return strtolower("{$tenantId}/{$documentId}")."/{$keyName}";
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
