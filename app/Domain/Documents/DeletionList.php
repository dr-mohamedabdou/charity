<?php

namespace App\Domain\Documents;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Which files were deleted because people decided so. A file outside the backups of the database and of the documents,
 * because going back to those would bring the files back. Only IDs and times.
 */
class DeletionList
{
    /** Before the file itself is deleted, so that none is missing here. */
    public function add(string $tenantId, string $documentId): void
    {
        if ($this->exists() && in_array([$tenantId, $documentId], $this->entries(), true)) {
            return;
        }

        $path = $this->path();
        @mkdir(dirname($path), 0700, true);
        $line = now()->toIso8601ZuluString()." {$tenantId} {$documentId}\n";
        $file = @fopen($path, 'ab');
        $isSaved = $file !== false && @chmod($path, 0600) && flock($file, LOCK_EX) && @fwrite($file, $line) === strlen($line) && @fsync($file);

        if ($file !== false) {
            fclose($file);
        }

        if (! $isSaved) {
            throw new RuntimeException('The list of deleted documents cannot be written. See DOCUMENTS_DELETION_LIST.');
        }
    }

    public function exists(): bool
    {
        return is_file($this->path());
    }

    /** @return list<array{string, string}> Tenant and document. */
    public function entries(): array
    {
        $lines = @file($this->path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            throw new RuntimeException('The list of deleted documents cannot be read. See DOCUMENTS_DELETION_LIST.');
        }

        return array_map(function (string $line) {
            [, $tenant, $document] = [...explode(' ', $line), '', ''];

            // Guessing would leave out a file that must go.
            return Str::isUuid($tenant) && Str::isUuid($document) ? [$tenant, $document]
                : throw new RuntimeException('The list of deleted documents is damaged. Correct the line first: '.Str::limit($line, 120));
        }, $lines);
    }

    private function path(): string
    {
        $path = (string) config('documents.deletion_list');

        if ($path === '' || str_starts_with($path, rtrim(Storage::disk(DocumentStore::DISK)->path(''), '/').'/')) {
            throw new RuntimeException('DOCUMENTS_DELETION_LIST must name a file outside the folder for documents. Otherwise a restore would overwrite it.');
        }

        return $path;
    }
}
