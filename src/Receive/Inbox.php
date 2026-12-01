<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Receive;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Takes one chunk a page uploaded to this app (Http\ReceiveController), answering as the service would - the
 * recorder acts on each answer (schemas/README.md, "Uploading a chunk") - and writes it to the record disk as it
 * came. What cannot be known here (the person's yes against the chunk's own times, a leak in a masked chunk) is the
 * service's to judge when the chunk is passed on: such a chunk is kept at home and kept back.
 *
 * Whose a recording is, and which chunks came, are remembered in the app's cache for the hours a recording can
 * last, so a chunk costs one write to the disk and no read of it.
 */
final readonly class Inbox
{
    /** Longer than a recording lasts (the recorder ends one after two hours) with its tabs' leftovers. */
    private const REMEMBER = 4 * 3600;

    public function __construct(
        private RecordDisk $disk,
        private Receiving $receiving,
    ) {}

    /**
     * @param  array{sub: string, acct: ?string, env: string, rec: bool, mask: bool, consent_at: ?int, internal: bool, test: bool}  $claims  the token's, read already
     * @return array{int, ?string} the answer's status and, for a refusal, its word
     */
    public function take(string $recording, int $doc, int $seq, ?int $sent, array $claims, string $body, string $origin, ?string $agent): array
    {
        $environment = $this->receiving->environment();
        $owner = $this->owner($environment, $recording);

        if ($owner === null) {
            // A new recording. The forwarder may have heard that none is taken now; one erased here stays erased.
            if (($pause = Pause::now()) !== null) {
                return $pause;
            }

            if (Cache::has(self::erasedKey($recording))) {
                return [403, 'erased'];
            }
        } elseif (($changed = $this->changed($owner, $claims)) !== null) {
            return $changed;
        }

        // A repeat of a chunk that came: the first write wins, as at the service.
        if (! Cache::add(self::chunkKey($recording, $doc, $seq), true, self::REMEMBER)) {
            return [204, null];
        }

        $received = Date::now()->getTimestampMs();

        try {
            if ($owner === null) {
                $owner = [
                    ...$claims,
                    'origin' => $origin,
                    'agent' => $agent === null || $agent === '' ? null : mb_substr($agent, 0, 500),
                    'day' => gmdate('Y/m/d', intdiv($received, 1000)),
                    'began' => $received,
                ];
                $this->disk->begin($environment, $recording, $owner);
                Cache::put(self::ownerKey($recording), $owner, self::REMEMBER);
            } elseif ($owner['acct'] === null && $claims['acct'] !== null) {
                // The person had no account when it began: it takes the token's, once, as at the service.
                $owner['acct'] = $claims['acct'];
                $this->disk->begin($environment, $recording, $owner);
                Cache::put(self::ownerKey($recording), $owner, self::REMEMBER);
            }

            if (! $this->disk->put($environment, $recording, Chunk::name($doc, $seq, $sent, $received), $body)) {
                throw new \RuntimeException('The disk did not take it.');
            }
        } catch (Throwable $e) {
            Cache::forget(self::chunkKey($recording, $doc, $seq));
            Log::warning('My Beast sessions: a chunk could not be written to the record disk', ['reason' => $e->getMessage()]);

            // The recorder tries a chunk three times: the disk may be back by then.
            return [503, null];
        }

        return [204, null];
    }

    /** A person's (or an account's) recordings were erased from the record: their open tabs are told to stop. */
    public function erased(array $recordings): void
    {
        foreach ($recordings as $recording) {
            Cache::put(self::erasedKey($recording), true, 86400);
            Cache::forget(self::ownerKey($recording));
        }
    }

    /** @return array<string, mixed>|null */
    private function owner(string $environment, string $recording): ?array
    {
        $owner = Cache::get(self::ownerKey($recording));

        if (is_array($owner)) {
            return $owner;
        }

        // The cache forgot (it was cleared, or another server took the first chunk and shares no cache): the disk knows.
        $owner = $this->disk->owner($environment, $recording);

        if ($owner !== null) {
            Cache::put(self::ownerKey($recording), $owner, self::REMEMBER);
        }

        return $owner;
    }

    /**
     * A recording stays whose it began as, with its masking and its test mark: the service's own answers.
     *
     * @param  array<string, mixed>  $owner
     * @param  array<string, mixed>  $claims
     * @return array{int, string}|null
     */
    private function changed(array $owner, array $claims): ?array
    {
        return match (true) {
            $owner['sub'] !== $claims['sub'] => [404, 'not-found'],
            ($owner['acct'] ?? null) !== null && $claims['acct'] !== null && $owner['acct'] !== $claims['acct'] => [409, 'account'],
            ($owner['mask'] ?? true) !== $claims['mask'] => [409, 'masking'],
            ($owner['test'] ?? false) !== $claims['test'] => [409, 'test'],
            default => null,
        };
    }

    private static function ownerKey(string $recording): string
    {
        return 'mybeast-sessions:owner:'.$recording;
    }

    private static function chunkKey(string $recording, int $doc, int $seq): string
    {
        return 'mybeast-sessions:chunk:'.$recording.':'.$doc.':'.$seq;
    }

    private static function erasedKey(string $recording): string
    {
        return 'mybeast-sessions:erased:'.$recording;
    }
}
