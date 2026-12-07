<?php

declare(strict_types=1);

namespace App\Services\PressMaterials;

class PressMaterialOversizeException extends \RuntimeException
{
    public function __construct(
        public readonly int $bytes,
        public readonly int $maxBytes,
        string $message = 'Archivo rechazado por superar el tamaño máximo permitido.',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
