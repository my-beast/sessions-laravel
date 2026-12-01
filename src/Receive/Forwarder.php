<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Receive;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use MyBeast\Sessions\Laravel\Tokens\ClientTokenClaims;
use MyBeast\Sessions\Laravel\Tokens\TokenSigner;
use MyBeast\Sessions\Laravel\Transport\ServiceClient;
use MyBeast\Sessions\Laravel\Transport\TransportFailed;
use Throwable;

/**
 * Passes on what waits on the record disk (mybeast:sessions-forward, every minute): each chunk to the service's door
 * for a host (POST /v1/relayed/parts/{recording}), the one received first first, with a token signed as it is sent
 * from the claims the page's own token carried, then moves it out of the inbox. Under `nothing` it only moves.
 *
 * Under `no_person` a recording is signed as nobody's but its own (`anon:<recording>`, no account), and the browser's
 * name is cut to what the service keeps of one.
 *
 * A refusal that will not change keeps the chunk back for good, with the reason beside it. No answer, or one that
 * may change (429, a 5xx), ends the run: what is left waits for the next. So does an answer that is not the
 * service's - a redirect, a page of something in front of it, a wrong address's 404: only the door's own 204 takes
 * a chunk, and only its own word (`{"refused": …}`) keeps one back.
 */
final readonly class Forwarder
{
    /** Seconds a token signed for one send lives: longer than a slow send, far shorter than the service allows. */
    private const TOKEN_SECONDS = 300;

    /** Hours after it began that a recording's emptied inbox folder is cleared: longer than one lasts, with its tabs' leftovers. */
    private const OVER_AFTER_HOURS = 6;

    public function __construct(
        private RecordDisk $disk,
        private Receiving $receiving,
        private ?ServiceClient $client,
    ) {}

    /** @return array{sent: int, kept_back: int, moved: int, waiting: int} */
    public function run(): array
    {
        $done = ['sent' => 0, 'kept_back' => 0, 'moved' => 0, 'waiting' => 0];
        $sends = $this->receiving->sends();
        $signingKey = $this->receiving->signingKey();
        $owners = [];
        $refusedWhole = [];
        $chunks = $this->disk->waiting($this->receiving->perRun());

        foreach ($chunks as $at => $chunk) {
            $owner = $owners[$chunk->recording] ??= $this->disk->owner($chunk->environment, $chunk->recording) ?? [];

            if ($sends === Sends::NOTHING) {
                $this->disk->keep($chunk, $owner);
                $done['moved']++;

                continue;
            }

            // A chunk nobody owns (its owner.json is gone) can be signed for nobody: it stays at home.
            if ($owner === [] || isset($refusedWhole[$chunk->recording])) {
                $this->disk->keep($chunk, $owner, $refusedWhole[$chunk->recording] ?? 'no-owner');
                $done['kept_back']++;

                continue;
            }

            if ($this->client === null || $signingKey === null) {
                $done['waiting'] = count($chunks) - $at;
                break;
            }

            $body = $this->disk->read($chunk);

            if ($body === null) {
                continue; // Moved by another run meanwhile.
            }

            try {
                $response = $this->client->relay(
                    $chunk->recording,
                    (new TokenSigner($signingKey, $this->receiving->publicKey()))->sign($this->claims($owner, $chunk->recording, $sends)),
                    $chunk->doc,
                    $chunk->seq,
                    $chunk->sent,
                    $chunk->received,
                    $body,
                    $sends === Sends::NO_PERSON ? Sends::cutAgent($owner['agent'] ?? null) : ($owner['agent'] ?? null),
                );
            } catch (TransportFailed $e) {
                Log::warning('My Beast sessions: recordings wait on the record disk', ['reason' => $e->getMessage()]);
                $done['waiting'] = count($chunks) - $at;
                break;
            } catch (Throwable $e) {
                // Claims the contract refuses (a record written by hand): it will never be signed.
                $this->disk->keep($chunk, $owner, 'unsignable: '.mb_substr($e->getMessage(), 0, 200));
                $done['kept_back']++;

                continue;
            }

            $status = $response->status();
            $refused = is_string($response->json('refused')) ? $response->json('refused') : null;

            if ($status === 204) {
                $this->disk->keep($chunk, $owner);
                $done['sent']++;

                continue;
            }

            if ($status === 402) {
                // The plan has ended: nothing is taken. New recordings are refused at this app meanwhile.
                Pause::planEnded();
                $done['waiting'] = count($chunks) - $at;
                break;
            }

            if ($status === 403 && $refused === 'monthly-limit') {
                // This recording will not be taken this month; one already open at the service still is.
                Pause::monthFull();
                $refusedWhole[$chunk->recording] = 'monthly-limit';
                $this->disk->keep($chunk, $owner, 'monthly-limit');
                $done['kept_back']++;

                continue;
            }

            if ($status === 401 || $status === 408 || $status === 425 || $status === 429 || $status >= 500) {
                // 401: this server's secret or signing key is not the project's (any more) - every chunk would get it.
                Log::warning('My Beast sessions: the service did not take a recording\'s chunk; it waits', ['status' => $status, 'refused' => $refused]);
                $done['waiting'] = count($chunks) - $at;
                break;
            }

            if ($refused === null) {
                // Not the door's answer: it names every refusal. A gate or a page in front of the service, or this
                // server's MYBEAST_SESSIONS_URL naming another address, took nothing - and kept nothing back.
                Log::warning('My Beast sessions: an answer that is not the service\'s; recordings wait on the record disk', ['status' => $status, 'answer' => mb_substr($response->body(), 0, 120)]);
                $done['waiting'] = count($chunks) - $at;
                break;
            }

            // Before the person's yes, a leak in a masked chunk, another person's id, too big: it never fits.
            $this->disk->keep($chunk, $owner, $refused);
            $done['kept_back']++;
        }

        $this->disk->sweep(Date::now()->getTimestampMs() - self::OVER_AFTER_HOURS * 3_600_000);

        return $done;
    }

    /**
     * The claims a chunk is signed with as it is sent: its recording's own, fresh for these minutes.
     *
     * @param  array<string, mixed>  $owner
     */
    private function claims(array $owner, string $recording, string $sends): ClientTokenClaims
    {
        $now = Date::now()->getTimestamp();
        $withheld = $sends === Sends::NO_PERSON;

        return new ClientTokenClaims(
            subject: $withheld ? 'anon:'.$recording : (string) $owner['sub'],
            account: $withheld || ! is_string($owner['acct'] ?? null) ? null : $owner['acct'],
            environment: (string) ($owner['env'] ?? $this->receiving->environment()),
            record: true,
            mask: ($owner['mask'] ?? true) !== false,
            consentAt: is_int($owner['consent_at'] ?? null) ? $owner['consent_at'] : null,
            internal: ($owner['internal'] ?? false) === true,
            test: ($owner['test'] ?? false) === true,
            issuedAt: $now,
            expiresAt: $now + self::TOKEN_SECONDS,
        );
    }
}
