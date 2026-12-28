<?php

namespace App\Domain\Documents;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Which files were deleted because people decided so. A file outside the backups of the database and of the documents,
 * because going back to those would bring the files back. Only IDs and times.
 */
class DeletionList
{
    /** After it was decided for good, and before the file itself is deleted, so that the list names every deleted file and no other. */
    public function add(string $tenantId, string $documentId): void
    {
        $file = $this->open();

        try {
            $contents = (string) stream_get_contents($file);

            if (in_array([$tenantId, $documentId], $this->parse($contents), true)) {
                return;
            }

            // Half a line, from when the server stopped or the disk was full, or damaged later. Whatever it named is added again,
            // because the database knows it.
            $rest = $this->rest($contents);
            $size = strlen($contents) - strlen($rest);
            // Whoever edited the list may have left out the last end of a line.
            $line = ($size > 0 && $contents[$size - 1] !== "\n" ? "\n" : '').now()->toIso8601ZuluString()." {$tenantId} {$documentId}\n";

            if (($rest !== '' && ! ftruncate($file, $size)) || @fwrite($file, $line) !== strlen($line) || ! @fsync($file)) {
                @ftruncate($file, $size);
                $this->fail();
            }

            if ($rest !== '') {
                Log::channel('security')->warning('document_deletion_list.half_line_removed', ['line' => Str::limit($rest, 120)]);
            }
        } finally {
            fclose($file);
        }
    }

    /** Before anything is decided for good. */
    public function ensureUsable(): void
    {
        $file = $this->open();

        try {
            $contents = (string) stream_get_contents($file);
            $this->parse($contents);

            // Room for a line. Otherwise a hold would come too late, although the file is still there.
            $size = strlen($contents);
            $hasRoom = @fwrite($file, str_repeat("\n", 100)) === 100 && fflush($file);

            if (! ftruncate($file, $size) || ! $hasRoom) {
                $this->fail();
            }
        } finally {
            fclose($file);
        }
    }

    public function exists(): bool
    {
        return is_file($this->path());
    }

    /**
     * @param  bool  $isComplete  Whether also half a line at the end is an error, because the list may be a damaged copy.
     * @return list<array{string, string}> Tenant and document.
     */
    public function entries(bool $isComplete = false): array
    {
        $contents = @file_get_contents($this->path());

        if ($contents === false) {
            throw new RuntimeException('The list of deleted documents cannot be read. See DOCUMENTS_DELETION_LIST.');
        }

        if ($isComplete && ($rest = $this->rest($contents)) !== '') {
            throw new RuntimeException('The last line of the list of deleted documents is not complete. Correct it from another copy or the security log, or take it out if it cannot be known: '.Str::limit($rest, 120));
        }

        return $this->parse($contents);
    }

    /** @return array<string, int> Tenant and document with a slash between them as keys. Empty if there is no list. */
    public function names(): array
    {
        return $this->exists() ? array_flip(array_map(fn (array $entry) => strtolower(implode('/', $entry)), $this->entries())) : [];
    }

    /** @return list<array{string, string}> */
    private function parse(string $contents): array
    {
        $complete = substr($contents, 0, strlen($contents) - strlen($this->rest($contents)));

        return array_map(fn (string $line) => $this->entry($line)
            // Guessing would leave out a file that must go.
            ?? throw new RuntimeException('The list of deleted documents is damaged. Correct the line first: '.Str::limit($line, 120)), array_values(array_filter(explode("\n", $complete), fn (string $line) => trim($line) !== '')));
    }

    /** What stands after the last complete line. */
    private function rest(string $contents): string
    {
        $rest = Str::afterLast("\n{$contents}", "\n");

        // Complete all the same, after someone edited the list.
        return $this->entry($rest) === null ? $rest : '';
    }

    /** @return array{string, string}|null */
    private function entry(string $line): ?array
    {
        [, $tenant, $document] = [...explode(' ', trim($line)), '', '', ''];

        return Str::isUuid($tenant) && Str::isUuid($document) ? [$tenant, $document] : null;
    }

    /** @return resource Locked until it is closed. Everything is written at its end. */
    private function open()
    {
        $path = $this->path();
        @mkdir(dirname($path), 0700, true);
        $file = @fopen($path, 'a+b');

        if ($file === false || ! @chmod($path, 0600) || ! flock($file, LOCK_EX)) {
            $this->fail();
        }

        return $file;
    }

    private function fail(): never
    {
        throw new RuntimeException('The list of deleted documents cannot be written. See DOCUMENTS_DELETION_LIST.');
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
