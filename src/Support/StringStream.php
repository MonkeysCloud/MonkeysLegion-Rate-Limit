<?php
declare(strict_types=1);

namespace MonkeysLegion\RateLimit\Support;

use Psr\Http\Message\StreamInterface;

/**
 * MonkeysLegion Framework — Rate Limit Package
 *
 * Minimal PSR-7 stream implementation backed by a string.
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 *
 * @internal Used only by JsonResponse.
 */
final class StringStream implements StreamInterface
{
    private int $position = 0;

    public function __construct(
        private readonly string $content,
    ) {}

    public function __toString(): string
    {
        return $this->content;
    }

    public function close(): void
    {
        // No-op for string streams
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return strlen($this->content);
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= strlen($this->content);
    }

    public function isSeekable(): bool
    {
        return true;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->position = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => strlen($this->content) + $offset,
            default  => throw new \RuntimeException("Invalid whence: {$whence}"),
        };
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('Stream is not writable.');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        $result = substr($this->content, $this->position, $length);
        $this->position += strlen($result);
        return $result;
    }

    public function getContents(): string
    {
        $result = substr($this->content, $this->position);
        $this->position = strlen($this->content);
        return $result;
    }

    public function getMetadata(?string $key = null): mixed
    {
        return $key !== null ? null : [];
    }
}
