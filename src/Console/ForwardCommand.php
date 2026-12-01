<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Console;

use Illuminate\Console\Command;
use MyBeast\Sessions\Laravel\Receive\Forwarder;
use MyBeast\Sessions\Laravel\Receive\Receiving;
use MyBeast\Sessions\Laravel\Receive\Sends;

/**
 * Every minute (the SDK puts it on the scheduler while receiving is on): the chunks this app received and keeps on
 * its record disk are passed on to My Beast Sessions, or - with MYBEAST_SESSIONS_SENDS=nothing - only moved out of
 * the inbox.
 */
final class ForwardCommand extends Command
{
    protected $signature = 'mybeast:sessions-forward';

    protected $description = 'Pass the recordings this app received on to My Beast Sessions';

    public function handle(Receiving $receiving, Forwarder $forwarder): int
    {
        if (! $receiving->wanted()) {
            $this->line('Receiving is off (MYBEAST_SESSIONS_RECEIVE): the pages send their recordings to the service themselves.');

            return self::SUCCESS;
        }

        if (! $receiving->on()) {
            $this->error('Receiving is asked for and off, so the pages record nothing. '.$receiving->why());

            return self::FAILURE;
        }

        $done = $forwarder->run();

        $this->info($receiving->sends() === Sends::NOTHING
            ? "Nothing leaves this server (MYBEAST_SESSIONS_SENDS=nothing): {$done['moved']} chunk(s) kept in the record."
            : "Passed on {$done['sent']} chunk(s); {$done['kept_back']} kept back for good; {$done['waiting']} wait.");

        return self::SUCCESS;
    }
}
