<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Transport;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The host server talking to the service with its server secret (MYBEAST_SESSIONS_SECRET). Answers come back as they
 * are - each caller knows what its call's statuses mean (schemas/README.md); only no answer at all throws.
 */
final readonly class ServiceClient
{
    public function __construct(
        private string $url,
        private string $secret,
    ) {}

    /**
     * One batch to POST /v1/steps, gzip.
     *
     * @param  list<array<string, mixed>>  $steps
     *
     * @throws TransportFailed
     */
    public function sendSteps(array $steps, int $timeout): Response
    {
        $body = (string) gzencode((string) json_encode(['steps' => $steps], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return $this->call(fn (PendingRequest $http): Response => $http
            ->withHeaders(['Content-Encoding' => 'gzip'])
            ->withBody($body, 'application/json')
            ->post($this->url.'/v1/steps'), $timeout);
    }

    /**
     * One chunk a page uploaded to this app, passed on as it came: POST /v1/relayed/parts/{recording}
     * (schemas/README.md, "A chunk received by the host"). `$token` is signed as it is sent; `$received` is this
     * server's clock when it stored the chunk; `$agent` the page's browser.
     *
     * @throws TransportFailed
     */
    public function relay(string $recording, string $token, int $doc, int $seq, ?int $sent, int $received, string $body, ?string $agent, int $timeout = 15): Response
    {
        $query = http_build_query(array_filter(['t' => $token, 'doc' => $doc, 'seq' => $seq, 'sent' => $sent, 'received' => $received], fn (mixed $value): bool => $value !== null));

        return $this->call(fn (PendingRequest $http): Response => $http
            ->withHeaders(array_filter(['X-Relayed-Agent' => $agent === null ? null : mb_substr($agent, 0, 500)]))
            ->withBody($body, 'text/plain')
            ->post($this->url.'/v1/relayed/parts/'.rawurlencode($recording).'?'.$query), $timeout);
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  array<string, string>  $headers  e.g. Accept-Encoding: gzip for a big answer (the client unpacks it)
     *
     * @throws TransportFailed
     */
    public function request(string $method, string $path, ?array $json = null, int $timeout = 10, array $headers = []): Response
    {
        return $this->call(fn (PendingRequest $http): Response => $http->withHeaders($headers)->send($method, $this->url.$path, $json === null ? [] : ['json' => $json]), $timeout);
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     *
     * @throws TransportFailed
     */
    private function call(callable $request, int $timeout): Response
    {
        try {
            // A redirect is never followed: where it leads is not the service, whatever it answers.
            return $request(Http::withToken($this->secret)->acceptJson()->withoutRedirecting()->timeout($timeout)->connectTimeout(min(5, $timeout)));
        } catch (Throwable $e) {
            throw new TransportFailed('The sessions service could not be reached: '.$e->getMessage(), 0, $e);
        }
    }
}
