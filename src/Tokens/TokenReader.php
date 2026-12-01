<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Tokens;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Reads a client token a page sends back to this app's own receive route: the one this app signed (TokenSigner), so
 * the signing key it holds is all it takes. A token that does not hold - none, another project's, one that ran out,
 * a wrong signature, claims the contract does not know - reads as none, and the page is answered as the service
 * answers it (401: ask for a fresh one).
 */
final readonly class TokenReader
{
    private const ID = '/^[A-Za-z0-9._:-]{1,64}$/';

    private const ENVIRONMENT = '/^[a-z0-9_-]{1,32}$/';

    /** As the service allows a clock to be off (its tokens.leeway_seconds). */
    private const LEEWAY = 30;

    public function __construct(
        private SigningKey $key,
        private string $publicKey,
    ) {}

    /**
     * @return array{sub: string, acct: ?string, env: string, rec: bool, mask: bool, consent_at: ?int, internal: bool, test: bool}|null
     */
    public function read(?string $token): ?array
    {
        if ($token === null || $token === '' || strlen($token) > 4096) {
            return null;
        }

        // The library's leeway and clock are statics for the whole process: the host's own tokens keep theirs. The
        // clock is the app's (Date), as the signer's is - a token is read by the clock it was signed on.
        [$leeway, $timestamp] = [JWT::$leeway, JWT::$timestamp];

        try {
            JWT::$leeway = self::LEEWAY;
            JWT::$timestamp = Date::now()->getTimestamp();
            $claims = (array) JWT::decode($token, new Key($this->key->secret, 'HS256'));
        } catch (Throwable) {
            return null;
        } finally {
            [JWT::$leeway, JWT::$timestamp] = [$leeway, $timestamp];
        }

        $subject = $claims['sub'] ?? null;
        $account = $claims['acct'] ?? null;
        $environment = $claims['env'] ?? null;
        $consent = $claims['consent_at'] ?? null;

        if (($claims['v'] ?? null) !== 1 || ($claims['iss'] ?? null) !== $this->publicKey || ! is_int($claims['exp'] ?? null)) {
            return null;
        }

        if (! is_string($subject) || preg_match(self::ID, $subject) !== 1 || ! is_string($environment) || preg_match(self::ENVIRONMENT, $environment) !== 1) {
            return null;
        }

        if ($account !== null && (! is_string($account) || preg_match(self::ID, $account) !== 1)) {
            return null;
        }

        return [
            'sub' => $subject,
            'acct' => $account,
            'env' => $environment,
            'rec' => ($claims['rec'] ?? false) === true,
            // Masked unless the token says otherwise in so many words, as the recorder reads it.
            'mask' => ($claims['mask'] ?? true) !== false,
            'consent_at' => is_int($consent) && $consent > 0 ? $consent : null,
            'internal' => ($claims['internal'] ?? false) === true,
            'test' => ($claims['test'] ?? false) === true,
        ];
    }
}
