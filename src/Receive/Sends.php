<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Receive;

/**
 * What goes on to the service of what this app received (MYBEAST_SESSIONS_SENDS): everything, everything but the
 * person, or nothing - then a recording is kept at home only, on the record disk. The same three words as
 * mybeast/errors-laravel's setting. A word that is none of them reads as none: a typo must not send.
 */
final class Sends
{
    public const FULL = 'full';

    public const NO_PERSON = 'no_person';

    public const NOTHING = 'nothing';

    /** The setting, or null for a word that is none of the three. Unset reads as full, as before the setting was there. */
    public static function read(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return self::FULL;
        }

        $word = is_string($value) ? str_replace(['-', ' '], '_', strtolower(trim($value))) : null;

        return in_array($word, [self::FULL, self::NO_PERSON, self::NOTHING], true) ? $word : null;
    }

    /** Whether the setting was written at all: receiving needs it said, not assumed. */
    public static function said(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && self::read($value) !== null;
    }

    /**
     * A User-Agent cut to what the service keeps of one: the browser with its major version and the system's name.
     * "Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) … Chrome/126.0.6478.57 Safari/537.36" → "Mac OS X; Chrome/126".
     */
    public static function cutAgent(?string $agent): ?string
    {
        if ($agent === null || $agent === '') {
            return null;
        }

        $browser = null;

        foreach (['Edg', 'OPR', 'SamsungBrowser', 'Firefox', 'Chrome', 'Version'] as $token) {
            if (preg_match('#'.$token.'/(\d+)#', $agent, $m) === 1) {
                $browser = $token.'/'.$m[1];
                break;
            }
        }

        $system = null;

        foreach (['iPhone', 'iPad', 'Android', 'Windows', 'Mac OS X', 'Linux'] as $word) {
            if (str_contains($agent, $word)) {
                $system = $word;
                break;
            }
        }

        $kept = implode('; ', array_filter([$system, $browser]));

        return $kept === '' ? null : $kept;
    }
}
