<?php

namespace App\Services;

use RuntimeException;

class BackupOperationLock
{
    public function run(callable $operation): mixed
    {
        $handle = fopen(storage_path('app/backup-operation.lock'), 'c');
        if (! is_resource($handle)) {
            throw new RuntimeException('No se pudo bloquear la operación de respaldos.');
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException('Ya hay un respaldo o una restauración en curso.');
        }

        try {
            return $operation();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
