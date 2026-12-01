<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Receive;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/**
 * No new recording is taken for now: the forwarder heard so from the service - the month's recordings are used up
 * (until the 1st, UTC), or the plan has ended - and the receive route gives a page the very answer the service would
 * have, so its recorder stops instead of filling the disk with recordings nobody will take. A recording already
 * open goes on, as at the service. Kept in the app's cache, and it ends by itself.
 */
final class Pause
{
    private const KEY = 'mybeast-sessions:paused';

    /** @return array{int, ?string}|null the answer a new recording gets, or null when none is refused */
    public static function now(): ?array
    {
        $pause = Cache::get(self::KEY);

        return is_array($pause) && is_int($pause[0] ?? null) ? [$pause[0], $pause[1] ?? null] : null;
    }

    /** The month's recordings are used up: until the 1st, UTC. */
    public static function monthFull(): void
    {
        $now = Date::now('UTC');

        Cache::put(self::KEY, [403, 'monthly-limit'], max(60, $now->copy()->startOfMonth()->addMonth()->getTimestamp() - $now->getTimestamp()));
    }

    /** The plan has ended. Asked again in ten minutes: it may have been paid. */
    public static function planEnded(): void
    {
        Cache::put(self::KEY, [402, null], 600);
    }

    public static function end(): void
    {
        Cache::forget(self::KEY);
    }
}
