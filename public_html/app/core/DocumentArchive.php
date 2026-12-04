<?php

declare(strict_types=1);

namespace Causette\Storage;

use Generator;
use RuntimeException;

/** Writes a classic, uncompressed ZIP from authorized, bounded file streams. */
final class DocumentArchive
{
    // UTF-8 filenames and data descriptors let us compute each CRC while streaming.
    private const FLAGS = 0x0808;
    private const ZIP_VERSION = 20;
    private const DOS_DATE = 33; // 1980-01-01. The archive need not disclose file timestamps.
    private const DIRECTORY_END_SIZE = 22;
    private const LOCAL_HEADER_SIZE = 30;
    private const DESCRIPTOR_SIZE = 16;
    private const DIRECTORY_ENTRY_SIZE = 46;

    /** @var list<array{stream:resource, name:string, size:int}> */
    private array $files = [];
    private array $names = [];
    private int $length = self::DIRECTORY_END_SIZE;

    /** @param resource $stream */
    public function add($stream, string $originalName, int $size): void
    {
        $name = preg_replace('~[\p{Cc}\p{Cf}\\\\/:*?"<>|]+~u', '_', $originalName) ?? '';
        $name = trim($name, ' .');
        $name = $name === '' ? 'file' : $name;
        if (preg_match('/\A(?:aux|con|nul|prn|com[1-9¹²³]|lpt[1-9¹²³]) *(?:\.|\z)/iu', $name)) {
            $name = '_' . $name;
        }
        $dot = strrpos($name, '.');
        $stem = $dot === false ? $name : substr($name, 0, $dot);
        $extension = $dot === false ? '' : mb_strcut(substr($name, $dot), 0, 32, 'UTF-8');
        $index = 1;
        do {
            $suffix = $index === 1 ? '' : ' (' . $index . ')';
            $name = mb_strcut($stem, 0, 255 - strlen($extension . $suffix), 'UTF-8') . $suffix . $extension;
            $key = mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
            $index++;
        } while (isset($this->names[$key]));

        $this->names[$key] = true;
        $this->files[] = compact('stream', 'name', 'size');
        $this->length += $size + self::LOCAL_HEADER_SIZE + self::DESCRIPTOR_SIZE + self::DIRECTORY_ENTRY_SIZE + 2 * strlen($name);
    }

    public function size(): int
    {
        return $this->length;
    }

    /** @return Generator<int, string> */
    public function chunks(): Generator
    {
        $offset = 0;
        $directory = '';
        foreach ($this->files as ['stream' => $stream, 'name' => $name, 'size' => $size]) {
            $nameLength = strlen($name);
            yield pack('VvvvvvVVVvv', 0x04034b50, self::ZIP_VERSION, self::FLAGS, 0, 0, self::DOS_DATE,
                0, 0, 0, $nameLength, 0) . $name;

            $remaining = $size;
            $checksum = hash_init('crc32b');
            while ($remaining > 0) {
                $chunk = @fread($stream, min(65536, $remaining));
                if ($chunk === false || $chunk === '') {
                    throw new RuntimeException('Could not read the full document for its archive.');
                }
                $remaining -= strlen($chunk);
                hash_update($checksum, $chunk);
                yield $chunk;
            }
            $crc = unpack('N', hash_final($checksum, true))[1];
            yield pack('VVVV', 0x08074b50, $crc, $size, $size);

            $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, self::ZIP_VERSION, self::ZIP_VERSION, self::FLAGS,
                0, 0, self::DOS_DATE, $crc, $size, $size, $nameLength, 0, 0, 0, 0, 0, $offset) . $name;
            $offset += self::LOCAL_HEADER_SIZE + $nameLength + $size + self::DESCRIPTOR_SIZE;
        }

        $count = count($this->files);
        yield $directory;
        yield pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($directory), $offset, 0);
    }

    public function __destruct()
    {
        foreach ($this->files as ['stream' => $stream]) {
            fclose($stream);
        }
    }
}
