<?php

namespace App\Http\Controllers;

use App\Jobs\RestoreBackup;
use App\Jobs\RunBackup;
use App\Services\BackupArchives;
use App\Services\BackupRestorer;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BackupController extends Controller
{
    public function download(string $backup, BackupArchives $archives): StreamedResponse
    {
        $this->authorizeBackupManagement('backups.download');
        $path = $archives->relativePath($backup);
        Audit::record('backup.downloaded', properties: ['file' => $backup]);

        return Storage::disk('backups')->download($path, $backup, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function restore(Request $request, string $backup, BackupArchives $archives): RedirectResponse
    {
        $this->authorizeBackupManagement('backups.restore');
        $request->validate(['confirmation' => ['required', 'in:RESTAURAR']]);
        $archives->relativePath($backup);
        Audit::record('backup.restore.requested', properties: [
            'file' => $backup,
            'requested_by' => $request->user()->id,
        ]);
        Bus::chain([
            new RunBackup,
            new RestoreBackup($backup, (int) $request->user()->id),
        ])->dispatch();

        return redirect()->route('backups')->with('status', 'Restauración solicitada. Se creará un respaldo de seguridad antes de reemplazar la base de datos y los archivos privados.');
    }

    public function upload(Request $request, BackupArchives $archives, BackupRestorer $restorer): RedirectResponse
    {
        $this->authorizeBackupManagement('backups.upload');
        $validated = $request->validate([
            'backup_file' => ['required', 'file', 'mimes:zip', 'extensions:zip', 'max:1048576'],
        ]);
        $upload = $validated['backup_file'];
        if (! $upload instanceof UploadedFile || ! $upload->isValid()) {
            return back()->withErrors(['backup_file' => 'No se pudo recibir el archivo ZIP completo.']);
        }

        $archivePath = $upload->getRealPath();
        if (! is_string($archivePath)) {
            return back()->withErrors(['backup_file' => 'No se pudo leer el archivo ZIP subido.']);
        }

        try {
            $restorer->validateArchive($archivePath);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['backup_file' => $exception->getMessage()]);
        }

        $filename = $archives->storeUploaded($upload);
        Audit::record('backup.uploaded', properties: ['file' => $filename]);

        return redirect()->route('backups')->with('status', 'Respaldo subido y validado. Ya puedes restaurarlo desde la lista.');
    }

    private function authorizeBackupManagement(string $permission): void
    {
        Gate::authorize($permission);
        abort_unless(request()->user()?->hasRole('Administrador'), 403);
    }
}
