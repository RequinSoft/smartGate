<?php

namespace App\Exceptions;

use RuntimeException;

class HikCentralResponseException extends RuntimeException
{
    public function __construct(public readonly ?string $hikCode = null, public readonly ?string $hikMessage = null)
    {
        parent::__construct('HikCentral devolvió una respuesta inválida o un código de error.');
    }

    public function rejectedEventType(): bool
    {
        return $this->hikCode === '2' && str_contains((string) $this->hikMessage, 'eventType');
    }
}
