<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use MyBeast\Sessions\Laravel\Receive\Inbox;
use MyBeast\Sessions\Laravel\Receive\Origin;
use MyBeast\Sessions\Laravel\Receive\Receiving;
use MyBeast\Sessions\Laravel\Tokens\TokenReader;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST {receive path}/v1/parts/{recording}?key=pk_…&t=<token>&doc=&seq=&sent= - one chunk of a recording, received
 * by this app instead of the service: the same request @mybeast/sessions sends the service, so a page only needs
 * this app's address as its `url`. Answered by the contract's table (schemas/README.md, "Uploading a chunk"), with
 * CORS headers on every answer to a listed origin, because the recorder reads each one.
 *
 * Nothing of the request is kept but the chunk, its place, the token's claims and the browser's name.
 */
final class ReceiveController
{
    public function __invoke(Request $request, string $recording, Receiving $receiving, Inbox $inbox): Response
    {
        $origin = Origin::normalize($request->headers->get('Origin'));
        $key = $request->query('key');

        // One bare answer for an origin, a key or a setting that does not fit, as the service gives.
        if (! $receiving->on() || ! $receiving->allows($origin) || ! is_string($key) || ! hash_equals($receiving->publicKey(), $key)) {
            return response()->json(['message' => 'refused'], 403);
        }

        $cors = [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Methods' => 'POST',
            'Access-Control-Allow-Headers' => 'Content-Type',
            'Access-Control-Max-Age' => '7200',
            'Vary' => 'Origin',
        ];
        $refuse = static fn (int $status, string $word): Response => response()->json(['refused' => $word], $status)->withHeaders($cors);

        if ($request->isMethod('OPTIONS')) {
            return response('', 204)->withHeaders($cors);
        }

        $doc = self::number($request->query('doc'), 65535);
        $seq = self::number($request->query('seq'), 4294967295);
        $sent = $request->query('sent') === null ? null : self::number($request->query('sent'), 99999999999999);

        if ($doc === null || $seq === null || ($request->query('sent') !== null && $sent === null)) {
            return response()->json(['message' => 'doc and seq are whole numbers; sent is unix milliseconds.'], 422)->withHeaders($cors);
        }

        // The browser mints ids with crypto.randomUUID(): anything else names no recording.
        if (! Str::isUuid($recording)) {
            return $refuse(404, 'not-found');
        }

        $body = $request->getContent();

        if (strlen($body) > $receiving->maxBytes()) {
            return $refuse(413, 'too-large');
        }

        // Magic bytes 1f 8b; at least the 10-byte header and the 8-byte trailer.
        if (strlen($body) < 18 || ! str_starts_with($body, "\x1f\x8b")) {
            return $refuse(422, 'unreadable');
        }

        // ISIZE, the trailer's last 4 bytes: the unpacked length. A bomb says so up front.
        if (unpack('V', substr($body, -4))[1] > $receiving->maxRawBytes()) {
            return $refuse(413, 'too-large');
        }

        $token = $request->query('t');
        $signingKey = $receiving->signingKey();
        $claims = $signingKey === null ? null : (new TokenReader($signingKey, $receiving->publicKey()))->read(is_string($token) ? $token : null);

        if ($claims === null) {
            return $refuse(401, 'token');
        }

        if (! $claims['rec'] || $claims['consent_at'] === null) {
            return $refuse(403, 'not-recording');
        }

        if (! $claims['mask'] && $receiving->maskRequired()) {
            return $refuse(403, 'mask-required');
        }

        [$status, $refused] = $inbox->take(strtolower($recording), $doc, $seq, $sent, $claims, $body, (string) $origin, $request->userAgent());

        return $refused === null
            ? response('', $status)->withHeaders($cors)
            : $refuse($status, $refused);
    }

    /** A whole number from 0 to $max written in digits, or null. */
    private static function number(mixed $value, int $max): ?int
    {
        return is_string($value) && preg_match('/^\d{1,15}$/', $value) === 1 && (int) $value <= $max ? (int) $value : null;
    }
}
