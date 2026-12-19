<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class BackupArchives
{
    /**
     * @return list<string>
     */
    public function files(): array
    {
        return collect(Storage::disk('backups')->files(config('backup.backup.name')))
            ->filter(fn (string $file) => str_ends_with(strtolower($file), '.zip'))
            ->sortDesc()
            ->values()
            ->all();
    }

    public function relativePath(string $filename): string
    {
        abort_unless(
            $filename === basename($filename)
                && ! str_contains($filename, '\\')
                && str_ends_with(strtolower($filename), '.zip'),
            404,
        );

        $relativePath = config('backup.backup.name').'/'.$filename;
        abort_unless(Storage::disk('backups')->exists($relativePath), 404);

        return $relativePath;
    }

    public function absolutePath(string $filename): string
    {
        return Storage::disk('backups')->path($this->relativePath($filename));
    }

    public function storeUploaded(UploadedFile $upload): string
    {
        $filename = 'uploaded-'.now()->utc()->format('Ymd-His').'-'.Str::uuid().'.zip';
        if (! Storage::disk('backups')->putFileAs(config('backup.backup.name'), $upload, $filename)) {
            throw new RuntimeException('No se pudo guardar el respaldo subido.');
        }

        return $filename;
    }
}
