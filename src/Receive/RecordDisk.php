<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Receive;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The record at home: a disk of the host's (MYBEAST_SESSIONS_RECORD_DISK - a bucket in its own cloud, or a folder)
 * where every chunk a page uploaded is written as it came, before anything is sent.
 *
 *   {prefix}/inbox/{environment}/{recording}/{doc}-{seq}-{sent}-{received}.gz   waits to be passed on
 *   {prefix}/inbox/{environment}/{recording}/owner.json                          whose it is: the token's claims
 *   {prefix}/inbox/{environment}/{recording}/began-{unix ms}                     when it began, read off a listing
 *   {prefix}/kept/{environment}/{yyyy}/{mm}/{dd}/{recording}/…                   passed on, or kept back for good
 *   {prefix}/people/{hash of the person}/{recording}.json                        finds a person's recordings to erase
 *   {prefix}/accounts/{hash of the account}/{recording}.json                     and an account's
 *
 * How long it is kept is the disk's own rule (a bucket's lifecycle): nothing here removes a chunk but an erasure.
 */
final readonly class RecordDisk
{
    public function __construct(
        private string $disk,
        private string $prefix,
    ) {}

    /** @param  array<string, mixed>  $owner */
    public function begin(string $environment, string $recording, array $owner): void
    {
        $this->files()->put($this->inbox($environment, $recording).'/owner.json', (string) json_encode($owner));

        if (is_int($owner['began'] ?? null)) {
            // Empty, and named for the moment: sweep() tells a recording long over from a listing alone.
            $this->files()->put($this->inbox($environment, $recording).'/began-'.$owner['began'], '');
        }

        // Each marker names the other, so erasing by the person takes the account's marker too, and the other way round.
        $person = $this->marker('people', (string) $owner['sub'], $recording);
        $account = is_string($owner['acct'] ?? null) ? $this->marker('accounts', $owner['acct'], $recording) : null;
        $mark = (string) json_encode(['environment' => $environment, 'day' => $owner['day'] ?? null, 'markers' => array_values(array_filter([$person, $account]))]);

        $this->files()->put($person, $mark);

        if ($account !== null) {
            $this->files()->put($account, $mark);
        }
    }

    public function put(string $environment, string $recording, string $name, string $body): bool
    {
        return $this->files()->put($this->inbox($environment, $recording).'/'.$name, $body) !== false;
    }

    /** @return array<string, mixed>|null whose a recording is, while it waits or once it is kept */
    public function owner(string $environment, string $recording, ?string $day = null): ?array
    {
        foreach (array_filter([$this->inbox($environment, $recording), $day === null ? null : $this->kept($environment, $day, $recording)]) as $folder) {
            $owner = $this->files()->exists($folder.'/owner.json') ? json_decode((string) $this->files()->get($folder.'/owner.json'), true) : null;

            if (is_array($owner) && is_string($owner['sub'] ?? null)) {
                return $owner;
            }
        }

        return null;
    }

    /** @return list<Chunk> what waits, the one received first first, at most $limit */
    public function waiting(int $limit): array
    {
        $inbox = $this->prefix.'/inbox';
        $chunks = array_values(array_filter(array_map(static fn (string $file): ?Chunk => Chunk::at($file, $inbox), $this->files()->allFiles($inbox))));

        usort($chunks, static fn (Chunk $a, Chunk $b): int => [$a->received, $a->recording, $a->doc, $a->seq] <=> [$b->received, $b->recording, $b->doc, $b->seq]);

        return array_slice($chunks, 0, $limit);
    }

    public function count(): int
    {
        return count($this->waiting(PHP_INT_MAX));
    }

    /**
     * Clears the inbox of recordings long over: a folder with no chunk left in it, begun before $before (unix ms) -
     * longer ago than a recording lasts, so no chunk of it is still to come. Without this each recording would leave
     * its owner.json behind, and the listing every run reads would only grow. What was kept is not touched.
     *
     * @return int how many folders went
     */
    public function sweep(int $before): int
    {
        $files = $this->files()->allFiles($this->prefix.'/inbox');
        $waiting = [];
        $began = [];

        foreach ($files as $file) {
            if (str_ends_with($file, '.gz')) {
                $waiting[dirname($file)] = true;
            } elseif (preg_match('#/began-(\d+)$#', $file, $m) === 1) {
                $began[dirname($file)] = (int) $m[1];
            }
        }

        $swept = 0;

        foreach ($began as $folder => $at) {
            if ($at < $before && ! isset($waiting[$folder])) {
                $this->files()->deleteDirectory($folder);
                $swept++;
            }
        }

        return $swept;
    }

    public function read(Chunk $chunk): ?string
    {
        return $this->files()->get($chunk->path);
    }

    /**
     * A chunk leaves the inbox for good: passed on, or - with a reason - kept back because the service will never
     * take it. Its recording's owner.json goes with the first one, so the kept folder says whose it is.
     *
     * @param  array<string, mixed>  $owner
     */
    public function keep(Chunk $chunk, array $owner, ?string $reason = null): void
    {
        $folder = $this->kept($chunk->environment, (string) ($owner['day'] ?? gmdate('Y/m/d', intdiv($chunk->received, 1000))), $chunk->recording);

        if (! $this->files()->exists($folder.'/owner.json')) {
            $this->files()->put($folder.'/owner.json', (string) json_encode($owner));
        }

        $this->files()->move($chunk->path, $folder.'/'.$chunk->file());

        if ($reason !== null) {
            $this->files()->put($folder.'/'.$chunk->file().'.kept-back', $reason);
        }
    }

    /**
     * Removes every recording of a person (or an account) from the record: what waits and what is kept.
     *
     * @param  'people'|'accounts'  $kind
     * @return list<string> the recordings removed
     */
    public function erase(string $kind, string $id): array
    {
        $folder = $this->prefix.'/'.$kind.'/'.hash('sha256', $id);
        $removed = [];

        foreach ($this->files()->files($folder) as $marker) {
            $recording = basename($marker, '.json');
            $mark = json_decode((string) $this->files()->get($marker), true);
            $environment = is_array($mark) && is_string($mark['environment'] ?? null) ? $mark['environment'] : null;

            if ($environment !== null && preg_match('/^[0-9a-f-]{36}$/', $recording) === 1) {
                $this->files()->deleteDirectory($this->inbox($environment, $recording));

                if (is_string($mark['day'] ?? null)) {
                    $this->files()->deleteDirectory($this->kept($environment, $mark['day'], $recording));
                }

                $removed[] = $recording;
            }

            // Its markers, this one and the one under the other kind - only ones that are markers of this record.
            $markers = is_array($mark) && is_array($mark['markers'] ?? null) ? $mark['markers'] : [];

            foreach (array_unique([$marker, ...array_filter($markers, fn (mixed $other): bool => is_string($other) && preg_match('#^'.preg_quote($this->prefix, '#').'/(people|accounts)/[0-9a-f]{64}/[0-9a-f-]{36}\.json$#', $other) === 1)]) as $each) {
                $this->files()->delete($each);
            }
        }

        return $removed;
    }

    private function inbox(string $environment, string $recording): string
    {
        return $this->prefix.'/inbox/'.$environment.'/'.$recording;
    }

    private function kept(string $environment, string $day, string $recording): string
    {
        return $this->prefix.'/kept/'.$environment.'/'.$day.'/'.$recording;
    }

    private function marker(string $kind, string $id, string $recording): string
    {
        return $this->prefix.'/'.$kind.'/'.hash('sha256', $id).'/'.$recording.'.json';
    }

    private function files(): Filesystem
    {
        return Storage::disk($this->disk);
    }
}
