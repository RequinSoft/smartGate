<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

class BackupRestorer
{
    private const MAX_UNCOMPRESSED_BYTES = 5_368_709_120;

    public function __construct(private readonly BackupArchives $archives) {}

    public function restore(string $filename): void
    {
        $this->withStagedArchive($this->archives->absolutePath($filename), function (
            string $databaseDump,
            array $privateFiles,
            string $temporaryDirectory,
        ): void {
            $driver = $this->supportedDriver();
            $this->restorePrivateFiles($privateFiles);
            $this->restoreDatabase($databaseDump, $driver, $temporaryDirectory);
        });
    }

    public function validateArchive(string $archivePath): void
    {
        $this->withStagedArchive(
            $archivePath,
            fn (string $databaseDump, array $privateFiles, string $temporaryDirectory) => $this->supportedDriver(),
        );
    }

    private function supportedDriver(): string
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException("La restauración no está habilitada para la conexión {$driver}.");
        }

        return $driver;
    }

    private function withStagedArchive(string $archivePath, callable $operation): mixed
    {
        $password = config('backup.backup.password');

        $temporaryDirectory = storage_path('app/backup-restore-temp/'.Str::uuid());
        if (! mkdir($temporaryDirectory, 0700, true) && ! is_dir($temporaryDirectory)) {
            throw new RuntimeException('No se pudo preparar el espacio temporal de restauración.');
        }

        $zip = new ZipArchive;
        $result = $zip->open($archivePath, ZipArchive::RDONLY | ZipArchive::CHECKCONS);
        if ($result !== true) {
            File::deleteDirectory($temporaryDirectory);
            throw new RuntimeException('El archivo de respaldo no es un ZIP válido.');
        }

        try {
            if (is_string($password) && $password !== '' && ! $zip->setPassword($password)) {
                throw new RuntimeException('No se pudo configurar la contraseña del respaldo.');
            }
            [$databaseDump, $privateFiles] = $this->stageArchive($zip, $temporaryDirectory);

            return $operation($databaseDump, $privateFiles, $temporaryDirectory);
        } finally {
            $zip->close();
            if (! File::deleteDirectory($temporaryDirectory)) {
                Log::warning('No se pudo eliminar el espacio temporal de restauración.', ['archive' => $archivePath]);
            }
        }
    }

    /**
     * @return array{string, array<string, string>}
     */
    private function stageArchive(ZipArchive $zip, string $temporaryDirectory): array
    {
        $databaseDump = null;
        $privateFiles = [];
        $seenEntries = [];
        $uncompressedBytes = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            $name = $entry['name'] ?? null;
            if (! is_string($name) || $name === '' || str_contains($name, "\0")) {
                throw new RuntimeException('El respaldo contiene una ruta no válida.');
            }

            $normalized = str_replace('\\', '/', $name);
            $segments = explode('/', trim($normalized, '/'));
            if (in_array('..', $segments, true) || in_array('.', $segments, true)) {
                throw new RuntimeException('El respaldo contiene una ruta no permitida.');
            }
            if (isset($seenEntries[$normalized])) {
                throw new RuntimeException('El respaldo contiene rutas duplicadas.');
            }
            $seenEntries[$normalized] = true;

            if (str_ends_with($normalized, '/')) {
                continue;
            }

            $size = (int) ($entry['size'] ?? -1);
            $uncompressedBytes += $size;
            if ($size < 0 || $uncompressedBytes > self::MAX_UNCOMPRESSED_BYTES) {
                throw new RuntimeException('El contenido del respaldo supera el límite permitido.');
            }

            $privatePath = $this->privatePath($normalized);
            if ($privatePath !== null) {
                if (isset($privateFiles[$privatePath])) {
                    throw new RuntimeException('El respaldo contiene archivos privados duplicados.');
                }

                $target = $temporaryDirectory.'/private/'.$privatePath;
                $this->copyArchiveEntry($zip, $name, $target, $size);
                $privateFiles[$privatePath] = $target;

                continue;
            }

            if (str_ends_with(strtolower($normalized), '.sql') && $databaseDump === null) {
                $databaseDump = $temporaryDirectory.'/database.sql';
                $this->copyArchiveEntry($zip, $name, $databaseDump, $size);

                continue;
            }

            throw new RuntimeException('El respaldo contiene archivos que SmartGate no reconoce.');
        }

        if ($databaseDump === null || filesize($databaseDump) === 0) {
            throw new RuntimeException('El respaldo no contiene un volcado de base de datos válido.');
        }

        return [$databaseDump, $privateFiles];
    }

    private function privatePath(string $entry): ?string
    {
        $path = '/'.ltrim($entry, '/');
        $marker = '/storage/app/private/';
        $position = strrpos($path, $marker);
        if ($position === false) {
            return null;
        }

        $relative = substr($path, $position + strlen($marker));
        if ($relative === '' || str_contains($relative, '\\') || str_starts_with($relative, '/')) {
            throw new RuntimeException('El respaldo contiene una ruta privada no válida.');
        }

        return $relative;
    }

    private function copyArchiveEntry(ZipArchive $zip, string $name, string $target, int $expectedSize): void
    {
        if ($expectedSize < 0) {
            throw new RuntimeException('El respaldo contiene una entrada incompleta.');
        }

        $input = $zip->getStream($name);
        if (! is_resource($input)) {
            throw new RuntimeException('No se pudo leer una entrada del respaldo. Si está cifrado, verifique BACKUP_ARCHIVE_PASSWORD.');
        }

        $directory = dirname($target);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            fclose($input);
            throw new RuntimeException('No se pudo preparar un archivo de restauración.');
        }

        $output = fopen($target, 'xb');
        if (! is_resource($output)) {
            fclose($input);
            throw new RuntimeException('No se pudo escribir un archivo de restauración.');
        }

        try {
            $copied = stream_copy_to_stream($input, $output);
            if ($copied === false || $copied !== $expectedSize) {
                throw new RuntimeException('No se pudo leer completamente una entrada del respaldo.');
            }
        } finally {
            fclose($input);
            fclose($output);
        }

        chmod($target, 0600);
    }

    /**
     * @param  array<string, string>  $privateFiles
     */
    private function restorePrivateFiles(array $privateFiles): void
    {
        $disk = Storage::disk('local');
        foreach (array_chunk($disk->allFiles(), 500) as $existingFiles) {
            $disk->delete($existingFiles);
        }

        foreach ($privateFiles as $path => $stagedFile) {
            $stream = fopen($stagedFile, 'rb');
            if (! is_resource($stream)) {
                throw new RuntimeException('No se pudo abrir un archivo privado del respaldo.');
            }

            try {
                if (! $disk->put($path, $stream)) {
                    throw new RuntimeException('No se pudo restaurar un archivo privado.');
                }
            } finally {
                fclose($stream);
            }
        }
    }

    private function restoreDatabase(string $databaseDump, string $driver, string $temporaryDirectory): void
    {
        try {
            if ($driver === 'sqlite') {
                $this->restoreSqlite($databaseDump);

                return;
            }

            $this->restoreMysql($databaseDump, $temporaryDirectory);
            DB::purge();
        } catch (Throwable $exception) {
            Log::error('Falló la restauración de la base de datos.', ['exception' => $exception]);
            throw new RuntimeException('Falló la restauración de la base de datos. El respaldo de seguridad anterior permanece disponible.');
        }
    }

    private function restoreSqlite(string $databaseDump): void
    {
        $pdo = DB::connection()->getPdo();
        $objects = $pdo->query("SELECT type, name FROM sqlite_master WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%'")
            ->fetchAll(PDO::FETCH_ASSOC);

        $pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            foreach ($objects as $object) {
                $name = str_replace('"', '""', $object['name']);
                $type = $object['type'] === 'view' ? 'VIEW' : 'TABLE';
                $pdo->exec("DROP {$type} IF EXISTS \"{$name}\"");
            }

            $sql = file_get_contents($databaseDump);
            if (! is_string($sql) || $sql === '') {
                throw new RuntimeException('El volcado de la base de datos está vacío.');
            }
            $pdo->exec($sql);
        } finally {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    private function restoreMysql(string $databaseDump, string $temporaryDirectory): void
    {
        $connectionName = DB::getDefaultConnection();
        $connection = DB::connection($connectionName);
        $config = $connection->getConfig();
        $database = $config['database'] ?? null;
        if (! is_string($database) || $database === '') {
            throw new RuntimeException('La conexión de base de datos no tiene un nombre configurado.');
        }

        $connection->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($connection->select('SHOW FULL TABLES') as $table) {
                $values = array_values((array) $table);
                $name = str_replace('`', '``', (string) ($values[0] ?? ''));
                if ($name === '') {
                    continue;
                }
                $type = str_contains(strtoupper((string) ($values[1] ?? '')), 'VIEW') ? 'VIEW' : 'TABLE';
                $connection->statement("DROP {$type} IF EXISTS `{$name}`");
            }
        } finally {
            $connection->statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $credentialsFile = $temporaryDirectory.'/mysql.cnf';
        $credentials = [
            '[client]',
            'user='.$this->mysqlOption((string) ($config['username'] ?? '')),
            'password='.$this->mysqlOption((string) ($config['password'] ?? '')),
        ];
        if (filled($config['unix_socket'] ?? null)) {
            $credentials[] = 'socket='.$this->mysqlOption((string) $config['unix_socket']);
        } else {
            $credentials[] = 'host='.$this->mysqlOption((string) ($config['host'] ?? '127.0.0.1'));
            $credentials[] = 'port='.(int) ($config['port'] ?? 3306);
        }
        if (filled($config['charset'] ?? null)) {
            $credentials[] = 'default-character-set='.$this->mysqlOption((string) $config['charset']);
        }
        $sslCaAttribute = 'Pdo\\Mysql::ATTR_SSL_CA';
        $sslCaOption = defined($sslCaAttribute) ? constant($sslCaAttribute) : null;
        if ($sslCaOption !== null && filled($config['options'][$sslCaOption] ?? null)) {
            $credentials[] = 'ssl-ca='.$this->mysqlOption((string) $config['options'][$sslCaOption]);
        }
        if (file_put_contents($credentialsFile, implode(PHP_EOL, $credentials).PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('No se pudieron preparar las credenciales temporales de base de datos.');
        }
        chmod($credentialsFile, 0600);

        $input = fopen($databaseDump, 'rb');
        if (! is_resource($input)) {
            throw new RuntimeException('No se pudo abrir el volcado de base de datos.');
        }

        try {
            $process = new Process(['mysql', '--defaults-extra-file='.$credentialsFile, '--database='.$database]);
            $process->setInput($input);
            $process->setTimeout(1700);
            $process->run();
            if (! $process->isSuccessful()) {
                Log::error('El cliente MySQL rechazó el volcado del respaldo.', [
                    'exit_code' => $process->getExitCode(),
                    'error' => Str::limit($process->getErrorOutput(), 1000),
                ]);
                throw new RuntimeException('El cliente MySQL no pudo importar el volcado.');
            }
        } finally {
            fclose($input);
        }
    }

    private function mysqlOption(string $value): string
    {
        return '"'.str_replace(
            ['\\', '"', "\n", "\r", "\t"],
            ['\\\\', '\\"', '\\n', '\\r', '\\t'],
            $value,
        ).'"';
    }
}
