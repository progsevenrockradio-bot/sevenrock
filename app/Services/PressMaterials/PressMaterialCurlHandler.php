<?php

declare(strict_types=1);

namespace App\Services\PressMaterials;

use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Handler HTTP estrictamente basado en cURL para evitar cualquier fallback a StreamHandler.
 * Inyecta BoundedPrivateFileStream como sink al ejecutar la transferencia cURL real.
 */
final class PressMaterialCurlHandler
{
    private CurlHandler $curlHandler;

    private ?BoundedPrivateFileStream $stream = null;

    private bool $invoked = false;

    /** @var callable|null */
    private $onOversize;

    public function __construct(
        private readonly string $tempPath,
        private readonly int $maxBytes,
        ?callable $onOversize = null,
        ?CurlHandler $curlHandler = null,
    ) {
        $this->onOversize = $onOversize;
        $this->curlHandler = $curlHandler ?? new CurlHandler();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $options['stream'] = false;
        $this->stream = new BoundedPrivateFileStream($this->tempPath, $this->maxBytes, $this->onOversize);
        $options['sink'] = $this->stream;
        $this->invoked = true;

        return ($this->curlHandler)($request, $options);
    }

    public function innerHandler(): CurlHandler
    {
        return $this->curlHandler;
    }

    public function didInvokeCurl(): bool
    {
        return $this->invoked;
    }

    public function bytesWritten(): int
    {
        return $this->stream?->bytesWritten() ?? 0;
    }

    public function hasExceededLimit(): bool
    {
        return $this->stream?->hasExceededLimit() ?? false;
    }

    public function closeStream(): void
    {
        $this->stream?->close();
    }
}
