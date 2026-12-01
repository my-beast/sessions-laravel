<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Receive;

/** One chunk as it waits on the record disk: where it lies, and what its name says of it. */
final readonly class Chunk
{
    public function __construct(
        public string $path,
        public string $environment,
        public string $recording,
        public int $doc,
        public int $seq,
        /** The browser's clock as the upload left it, unix ms; null when the page did not say. */
        public ?int $sent,
        /** This server's clock when it stored the chunk, unix ms. */
        public int $received,
    ) {}

    /** `00001-0000000003-1796119200000-1796119200250.gz`: the page load, the upload, when it left and when it came. */
    public static function name(int $doc, int $seq, ?int $sent, int $received): string
    {
        return sprintf('%05d-%010d-%d-%d.gz', $doc, $seq, $sent ?? 0, $received);
    }

    /** A chunk from its path below the inbox (`{environment}/{recording}/{name}`), or null for any other file. */
    public static function at(string $path, string $inbox): ?self
    {
        $inside = ltrim(substr($path, strlen($inbox)), '/');

        if (preg_match('#^([a-z0-9_-]{1,32})/([0-9a-f-]{36})/(\d{5})-(\d{10})-(\d+)-(\d+)\.gz$#', $inside, $m) !== 1) {
            return null;
        }

        return new self($path, $m[1], $m[2], (int) $m[3], (int) $m[4], (int) $m[5] > 0 ? (int) $m[5] : null, (int) $m[6]);
    }

    public function file(): string
    {
        return basename($this->path);
    }
}
