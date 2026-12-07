<?php

declare(strict_types=1);

namespace App\Services\PressMaterials;

use GuzzleHttp\Psr7\Stream;
use Psr\Http\Message\StreamInterface;

/**
 * Flujo PSR-7 sobre archivo temporal privado que limita los bytes escritos en tiempo real.
 * Permite abortar cURL inmediatamente (retornando 0 en write) cuando se excede maxBytes.
 */
final class BoundedPrivateFileStream implements StreamInterface
{
    private Stream $inner;

    private int $bytesWritten = 0;

    private bool $exceededLimit = false;

    private bool $closed = false;

    /** @var callable|null */
    private $onOversize;

    public function __construct(
        string $tempPath,
        private readonly int $maxBytes,
        ?callable $onOversize = null,
    ) {
        $handle = @fopen($tempPath, 'w+b');
        if (! is_resource($handle)) {
            throw new PressMaterialTempStorageException('No se pudo abrir el archivo temporal privado para escritura progresiva.');
        }

        $this->inner = new Stream($handle);
        $this->onOversize = $onOversize;
    }

    public function __destruct()
    {
        $this->close();
    }

    public function bytesWritten(): int
    {
        return $this->bytesWritten;
    }

    public function hasExceededLimit(): bool
    {
        return $this->exceededLimit;
    }

    public function __toString(): string
    {
        return $this->inner->__toString();
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->inner->close();
    }

    public function detach()
    {
        $this->closed = true;

        return $this->inner->detach();
    }

    public function getSize(): ?int
    {
        return $this->inner->getSize();
    }

    public function tell(): int
    {
        return $this->inner->tell();
    }

    public function eof(): bool
    {
        return $this->inner->eof();
    }

    public function isSeekable(): bool
    {
        return $this->inner->isSeekable();
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->inner->seek($offset, $whence);
    }

    public function rewind(): void
    {
        $this->inner->rewind();
    }

    public function isWritable(): bool
    {
        return $this->inner->isWritable();
    }

    public function write(string $string): int
    {
        $len = strlen($string);
        if ($len === 0) {
            return 0;
        }

        if ($this->exceededLimit || ($this->bytesWritten + $len) > $this->maxBytes) {
            $this->exceededLimit = true;
            if ($this->onOversize !== null) {
                ($this->onOversize)();
            }

            return 0;
        }

        $written = $this->inner->write($string);
        $this->bytesWritten += $written;

        return $written;
    }

    public function isReadable(): bool
    {
        return $this->inner->isReadable();
    }

    public function read(int $length): string
    {
        return $this->inner->read($length);
    }

    public function getContents(): string
    {
        return $this->inner->getContents();
    }

    public function getMetadata(?string $key = null)
    {
        return $this->inner->getMetadata($key);
    }
}
