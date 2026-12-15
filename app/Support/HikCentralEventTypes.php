<?php

namespace App\Support;

/**
 * HikCentral OpenAPI access-control event codes (Artemis `eventType`).
 * Codes rejected by the production HikCentral as "eventType parameter error" are omitted.
 */
class HikCentralEventTypes
{
    public const SETTING = 'hikcentral_event_types';

    public const DEFAULT = [196893, 196890, 197127, 198914];

    public const CATALOG = [
        'Acceso concedido' => [
            196893 => 'Rostro autorizado',
            198914 => 'Tarjeta autorizada',
            197127 => 'Huella autorizada',
            196890 => 'Rostro + tarjeta autorizados',
            196888 => 'Rostro + huella autorizados',
            196889 => 'Rostro + contraseña autorizados',
            196892 => 'Rostro + tarjeta + huella autorizados',
            196891 => 'Rostro + contraseña + huella autorizados',
            196885 => 'Tarjeta + huella autorizadas',
            198915 => 'Tarjeta + contraseña autorizadas',
            196886 => 'Tarjeta + huella + contraseña autorizadas',
            196887 => 'Huella + contraseña autorizadas',
            196897 => 'No. de empleado + contraseña autorizados',
            196883 => 'Autenticación múltiple exitosa',
        ],
        'Acceso denegado' => [
            197151 => 'Rostro no autorizado',
            197160 => 'Reconocimiento facial fallido',
            197161 => 'Detección de persona viva fallida',
            197145 => 'Rostro + tarjeta fallidos',
            197141 => 'Rostro + huella fallidos',
            197143 => 'Rostro + contraseña fallidos',
            197634 => 'Tarjeta no registrada',
            197633 => 'Tarjeta vencida',
            197635 => 'Tarjeta sin permisos',
            197134 => 'Tarjeta + huella fallidas',
            197128 => 'Huella no coincide',
            197140 => 'Huella no registrada',
            197138 => 'Huella + contraseña fallidas',
            197158 => 'No. de empleado + contraseña fallidos',
            197384 => 'Fuera de horario permitido',
            197383 => 'Antipassback',
            198146 => 'Bloqueado por interbloqueo',
        ],
        'Puertas y alarmas' => [
            198657 => 'Puerta forzada',
            198400 => 'Puerta abierta demasiado tiempo',
            198919 => 'Apertura remota',
        ],
    ];

    public static function all(): array
    {
        return array_replace(...array_values(self::CATALOG));
    }

    public static function label(int|string|null $code): ?string
    {
        return is_numeric($code) ? (self::all()[(int) $code] ?? null) : null;
    }

    public static function outcome(int|string|null $code): ?string
    {
        if (! is_numeric($code)) {
            return null;
        }

        return match (true) {
            isset(self::CATALOG['Acceso concedido'][(int) $code]) => 'granted',
            isset(self::CATALOG['Acceso denegado'][(int) $code]) => 'denied',
            default => null,
        };
    }

    /**
     * @return list<int>
     */
    public static function selected(): array
    {
        $saved = Settings::get(self::SETTING);
        $codes = $saved === null ? self::DEFAULT : (json_decode($saved, true) ?: []);

        return array_values(array_intersect(array_map('intval', $codes), array_keys(self::all())));
    }
}
