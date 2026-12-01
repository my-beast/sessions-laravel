<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Receive;

use InvalidArgumentException;
use MyBeast\Sessions\Laravel\Tokens\SigningKey;

/**
 * Receiving at this app's own address (MYBEAST_SESSIONS_RECEIVE=true): the pages upload their recordings' chunks
 * here, not to the service. Each chunk is kept on a disk of this app's first (the record), and this server passes on
 * what MYBEAST_SESSIONS_SENDS lets leave. On only when everything it needs is said - a setting left out keeps it
 * off, with the reason in why(): a server that forgot a line must not send everything.
 */
final readonly class Receiving
{
    private const PUBLIC_KEY = '/^pk_[a-z0-9]{24}$/';

    private const SERVER_SECRET = '/^sk_[a-z0-9]{16}\.[A-Za-z0-9_-]{20,}$/';

    /** @param  array<string, mixed>  $config  config('mybeast-sessions') */
    public function __construct(
        private array $config,
    ) {}

    /** The host asked for it (MYBEAST_SESSIONS_RECEIVE=true), whether or not it can be on. */
    public function wanted(): bool
    {
        return $this->value('enabled', false) === true;
    }

    public function on(): bool
    {
        return $this->wanted() && $this->why() === null;
    }

    /** What keeps it off, in words for the log; null when nothing does. */
    public function why(): ?string
    {
        if (($this->config['enabled'] ?? true) !== true) {
            return 'MYBEAST_SESSIONS_ENABLED is false.';
        }

        if (! Sends::said($this->config['sends'] ?? null)) {
            return 'MYBEAST_SESSIONS_SENDS must say full, no_person or nothing: with receiving on, nothing is assumed.';
        }

        if (preg_match(self::PUBLIC_KEY, $this->publicKey()) !== 1) {
            return 'MYBEAST_SESSIONS_PUBLIC_KEY is missing: the pages name it with each chunk.';
        }

        if ($this->signingKey() === null) {
            return 'MYBEAST_SESSIONS_SIGNING_KEY is missing: a page is recorded only under a token this app signed.';
        }

        if ($this->origins() === []) {
            return 'MYBEAST_SESSIONS_RECEIVE_ORIGINS names no origin: list the sites whose pages upload here (https://app.example.com).';
        }

        // It names a folder on the record disk and a claim of every token: only a name the service takes.
        if (preg_match('/^[a-z0-9_-]{1,32}$/', $this->environment()) !== 1) {
            return 'MYBEAST_SESSIONS_ENVIRONMENT is not a name of lowercase letters, digits, _ and - (32 at the most).';
        }

        if ($this->disk() === null) {
            return 'MYBEAST_SESSIONS_RECORD_DISK is not set: a chunk is kept on a disk of this app before anything is sent.';
        }

        if ($this->sends() !== Sends::NOTHING && ! $this->canSend()) {
            return 'MYBEAST_SESSIONS_URL and MYBEAST_SESSIONS_SECRET are needed to pass the chunks on.';
        }

        return null;
    }

    /** The route's prefix: the pages post to {path}/v1/parts/{recording}. */
    public function path(): string
    {
        $path = trim((string) $this->value('path', 'mybeast/sessions'), '/');

        return $path === '' ? 'mybeast/sessions' : $path;
    }

    public function publicKey(): string
    {
        return (string) ($this->config['public_key'] ?? '');
    }

    public function signingKey(): ?SigningKey
    {
        try {
            return SigningKey::parse((string) ($this->config['signing_key'] ?? ''));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function sends(): string
    {
        return Sends::read($this->config['sends'] ?? null) ?? Sends::NOTHING;
    }

    /** The disk (config/filesystems.php) the record is kept on, or null. */
    public function disk(): ?string
    {
        $disk = $this->config['record_disk'] ?? null;

        return is_string($disk) && $disk !== '' ? $disk : null;
    }

    /** The folder on that disk everything of this SDK lies under. */
    public function prefix(): string
    {
        $prefix = trim((string) ($this->config['record_prefix'] ?? 'mybeast-sessions'), '/');

        return $prefix === '' ? 'mybeast-sessions' : $prefix;
    }

    public function environment(): string
    {
        return strtolower((string) ($this->config['environment'] ?? 'production'));
    }

    /** An unmasked chunk is refused here (the default): the service's own per-environment rule is not known to this app. */
    public function maskRequired(): bool
    {
        return $this->sends() === Sends::NO_PERSON || $this->value('mask_required', true) !== false;
    }

    /** @return list<string> the listed origins, each as the service would read it; what is no origin is left out */
    public function origins(): array
    {
        $listed = $this->value('origins', []);
        $listed = is_string($listed) ? explode(',', $listed) : (array) $listed;

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $origin): ?string => is_string($origin) ? Origin::normalize($origin) : null,
            $listed,
        ))));
    }

    public function allows(?string $origin): bool
    {
        return $origin !== null && in_array($origin, $this->origins(), true);
    }

    /** Uploads a minute: of one recording, and in all (the service's own numbers). */
    public function perMinute(string $what): int
    {
        $limits = $this->value('per_minute', []);

        return max(1, (int) (is_array($limits) && isset($limits[$what]) ? $limits[$what] : ($what === 'recording' ? 60 : 6000)));
    }

    /** Chunks one run of mybeast:sessions-forward passes on at the most. */
    public function perRun(): int
    {
        return max(1, (int) $this->value('forward_per_run', 600));
    }

    /** One upload as sent, and unpacked: the service's own caps. */
    public function maxBytes(): int
    {
        return 2 * 1024 * 1024;
    }

    public function maxRawBytes(): int
    {
        return 16 * 1024 * 1024;
    }

    public function serviceUrl(): string
    {
        return rtrim((string) ($this->config['url'] ?? ''), '/');
    }

    public function secret(): string
    {
        return (string) ($this->config['secret'] ?? '');
    }

    private function canSend(): bool
    {
        return filter_var((string) ($this->config['url'] ?? ''), FILTER_VALIDATE_URL) !== false
            && preg_match(self::SERVER_SECRET, $this->secret()) === 1;
    }

    /** A host's published config may predate `receive`, or replace it whole: every key is read with a default. */
    private function value(string $key, mixed $default): mixed
    {
        $receive = $this->config['receive'] ?? [];

        return is_array($receive) && array_key_exists($key, $receive) ? $receive[$key] : $default;
    }
}
