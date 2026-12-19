<?php

namespace App\Jobs;

use App\Services\BackupOperationLock;
use App\Services\BackupRestorer;
use App\Support\Audit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class RestoreBackup implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(
        public readonly string $filename,
        public readonly int $requestedBy,
    ) {}

    public function handle(BackupOperationLock $lock, BackupRestorer $restorer): void
    {
        try {
            $lock->run(fn () => $restorer->restore($this->filename));
            Audit::record('backup.restore.completed', properties: [
                'file' => $this->filename,
                'requested_by' => $this->requestedBy,
            ]);
        } catch (Throwable $exception) {
            Log::error('Falló la restauración solicitada desde la aplicación.', [
                'file' => $this->filename,
                'requested_by' => $this->requestedBy,
                'exception' => $exception,
            ]);
            try {
                Audit::record('backup.restore.failed', properties: [
                    'file' => $this->filename,
                    'requested_by' => $this->requestedBy,
                ]);
            } catch (Throwable $auditException) {
                Log::error('No se pudo registrar el fallo de restauración en la auditoría.', [
                    'exception' => $auditException,
                ]);
            }

            throw $exception;
        }
    }
}
