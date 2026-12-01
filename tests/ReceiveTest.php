<?php

declare(strict_types=1);

namespace MyBeast\Sessions\Laravel\Tests;

use ArrayObject;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use MyBeast\Sessions\Laravel\Facades\Sessions;
use MyBeast\Sessions\Laravel\SessionsServiceProvider;
use MyBeast\Sessions\Laravel\Tokens\ClientTokenClaims;
use MyBeast\Sessions\Laravel\Tokens\SigningKey;
use MyBeast\Sessions\Laravel\Tokens\TokenSigner;
use Orchestra\Testbench\TestCase;

/**
 * Receiving at the app's own address (MYBEAST_SESSIONS_RECEIVE): a page uploads here what it would upload to the
 * service, the chunk is kept on a disk of the app's, and mybeast:sessions-forward passes on what the setting lets
 * leave. Each test's settings are set before its app boots.
 */
final class ReceiveTest extends TestCase
{
    private const SECRET = 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc';

    private const SIGNING_KEY = 'sig_abcdefghijklmnop.0123456789abcdef0123456789abcdef0123456';

    private const PUBLIC_KEY = 'pk_aaaaaaaaaaaaaaaaaaaaaaaa';

    private const SITE = 'https://app.example.com';

    private const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.6478.57 Safari/537.36';

    /** @var array<string, mixed> what this test's app is configured with, over the defaults */
    private static array $settings = [];

    protected function getPackageProviders($app): array
    {
        return [SessionsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('mybeast-sessions', array_replace_recursive([
            'url' => 'https://sessions.example.test/',
            'secret' => self::SECRET,
            'public_key' => self::PUBLIC_KEY,
            'signing_key' => self::SIGNING_KEY,
            'environment' => 'Staging',
            'token_ttl' => 1800,
            'sends' => 'full',
            'record_disk' => 'record',
            'record_prefix' => 'mybeast-sessions',
            'receive' => ['enabled' => true, 'origins' => [self::SITE]],
        ], self::$settings));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('record');
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        self::$settings = [];
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_off_there_is_no_such_route_and_a_page_uploads_to_the_service(): void
    {
        $this->with(['receive' => ['enabled' => false]]);

        $this->page($this->id(), $this->events())->assertNotFound();
        $this->assertSame('https://sessions.example.test', Sessions::clientConfig(42, consentAt: now())['url']);
    }

    public function test_a_chunk_is_kept_as_it_came_and_passed_on_under_a_token_signed_as_it_is_sent(): void
    {
        $sent = $this->collect();
        $id = $this->id();
        $yes = now()->subHour();
        $t0 = now()->getTimestampMs();

        // The page is told to upload here.
        $config = Sessions::clientConfig(subject: 42, account: 'ws-1', consentAt: $yes);
        $this->assertSame('http://localhost/mybeast/sessions', $config['url']);

        $first = $this->gzip($this->events($t0 - 4000));
        $second = $this->gzip($this->events($t0 + 1000));
        $this->page($id, $first, seq: 0, sent: $t0, token: $config['token'])
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', self::SITE);
        $this->travel(5)->seconds();
        $this->page($id, $second, seq: 1, sent: $t0 + 5000, token: $config['token'])->assertNoContent();

        // On the disk, as they came, and whose they are; nothing has left yet.
        $inbox = "mybeast-sessions/inbox/staging/{$id}";
        $this->assertSame([
            "{$inbox}/00001-0000000000-{$t0}-{$t0}.gz",
            "{$inbox}/00001-0000000001-".($t0 + 5000).'-'.($t0 + 5000).'.gz',
            "{$inbox}/began-{$t0}",
            "{$inbox}/owner.json",
        ], Storage::disk('record')->files($inbox));
        $this->assertSame($first, Storage::disk('record')->get("{$inbox}/00001-0000000000-{$t0}-{$t0}.gz"));
        $owner = json_decode((string) Storage::disk('record')->get("{$inbox}/owner.json"), true);
        $this->assertSame(['42', 'ws-1', 'staging', $yes->getTimestampMs(), self::SITE, self::CHROME], [$owner['sub'], $owner['acct'], $owner['env'], $owner['consent_at'], $owner['origin'], $owner['agent']]);
        $this->assertCount(0, $sent);

        // Three hours later the forwarder runs.
        $this->travel(3)->hours();
        $this->assertSame(0, Artisan::call('mybeast:sessions-forward'));
        $this->assertStringContainsString('Passed on 2 chunk(s)', Artisan::output());

        $this->assertCount(2, $sent);
        [$a, $b] = $sent->getArrayCopy();
        $this->assertSame("https://sessions.example.test/v1/relayed/parts/{$id}", $a['url']);
        $this->assertSame(['Bearer '.self::SECRET, self::CHROME, 'text/plain'], [$a['authorization'], $a['agent'], $a['type']]);
        $this->assertSame([$first, $second], [$a['body'], $b['body']], 'The bytes the page sent, the one received first first.');
        $this->assertSame(['1', '0', (string) $t0, (string) $t0], [$a['query']['doc'], $a['query']['seq'], $a['query']['sent'], $a['query']['received']]);
        $this->assertSame(['1', (string) ($t0 + 5000)], [$b['query']['seq'], $b['query']['received']]);

        // The token is this server's, signed now, with what the page's own said.
        $claims = $this->claimsOf($a['query']['t']);
        $this->assertSame(['42', 'ws-1', 'staging', true, true, $yes->getTimestampMs()], [$claims['sub'], $claims['acct'], $claims['env'], $claims['rec'], $claims['mask'], $claims['consent_at']]);
        $this->assertSame(now()->getTimestamp(), $claims['iat']);
        $this->assertSame([], Fixtures::violations($claims, 'client-token.schema.json'));

        // Out of the inbox, into the record's kept part, under the day it began.
        $this->assertSame([], Storage::disk('record')->allFiles('mybeast-sessions/inbox/staging/'.$id.'/'.'nothing') ?: []);
        $this->assertSame(["{$inbox}/began-{$t0}", "{$inbox}/owner.json"], Storage::disk('record')->files($inbox), 'Whose it is stays while a chunk may still come.');
        $this->assertCount(3, Storage::disk('record')->files("mybeast-sessions/kept/staging/2026/12/01/{$id}"));

        // And a second run finds nothing to do.
        Artisan::call('mybeast:sessions-forward');
        $this->assertCount(2, $sent);

        // Long after a recording can still be going, its emptied folder leaves the inbox; what was kept stays.
        $this->travel(4)->hours();
        Artisan::call('mybeast:sessions-forward');
        $this->assertSame([], Storage::disk('record')->allFiles('mybeast-sessions/inbox'));
        $this->assertCount(3, Storage::disk('record')->files("mybeast-sessions/kept/staging/2026/12/01/{$id}"));
    }

    public function test_it_answers_the_recorder_by_the_contract(): void
    {
        Http::fake();
        $id = $this->id();
        $token = $this->token();

        $this->page($id, $this->events(), origin: 'https://evil.example.com')->assertStatus(403)->assertExactJson(['message' => 'refused'])->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->page($id, $this->events(), origin: null)->assertStatus(403);
        $this->page($id, $this->events(), key: 'pk_'.str_repeat('b', 24))->assertStatus(403);
        $this->call('OPTIONS', "/mybeast/sessions/v1/parts/{$id}?key=".self::PUBLIC_KEY, [], [], [], ['HTTP_ORIGIN' => self::SITE])->assertStatus(204)->assertHeader('Access-Control-Allow-Methods', 'POST');

        // From a listed origin every answer can be read, so the recorder acts on it.
        $this->page($id, $this->events(), doc: -1)->assertStatus(422)->assertHeader('Access-Control-Allow-Origin', self::SITE);
        $this->page('not-a-recording', $this->events())->assertStatus(404)->assertExactJson(['refused' => 'not-found']);
        $this->page($id, 'not gzip at all, but long enough')->assertStatus(422)->assertExactJson(['refused' => 'unreadable']);
        $this->page($id, "\x1f\x8b".str_repeat("\0", 2 * 1024 * 1024))->assertStatus(413)->assertExactJson(['refused' => 'too-large']);
        $this->page($id, substr($this->gzip($this->events()), 0, -4).pack('V', 17 * 1024 * 1024))->assertStatus(413);
        $this->page($id, $this->events(), token: '')->assertStatus(401)->assertExactJson(['refused' => 'token'])->assertHeader('Access-Control-Allow-Origin', self::SITE);
        $this->page($id, $this->events(), token: 'not.a.token')->assertStatus(401);
        $this->page($id, $this->events(), token: $this->token(['rec' => false, 'consent' => null]))->assertStatus(403)->assertExactJson(['refused' => 'not-recording']);
        $this->page($id, $this->events(), token: $this->token(['mask' => false]))->assertStatus(403)->assertExactJson(['refused' => 'mask-required']);
        $this->assertSame([], Storage::disk('record')->allFiles());

        // One that fits, and its repeat: stored once.
        $this->page($id, $this->events(), token: $token)->assertNoContent();
        $this->page($id, $this->events(), token: $token)->assertNoContent();
        $this->assertCount(1, array_filter(Storage::disk('record')->allFiles(), fn (string $file): bool => str_ends_with($file, '.gz')));

        // A token that ran out asks for a fresh one.
        $this->travel(31)->minutes();
        $this->page($id, $this->events(), seq: 1, token: $token)->assertStatus(401)->assertExactJson(['refused' => 'token']);
    }

    public function test_a_recording_stays_whose_it_began_as_and_the_disk_remembers(): void
    {
        $this->with(['receive' => ['mask_required' => false]]);
        $id = $this->id();

        $this->page($id, $this->events(), token: $this->token())->assertNoContent();

        $this->page($id, $this->events(), seq: 1, token: $this->token(['sub' => 'u-8']))->assertStatus(404)->assertExactJson(['refused' => 'not-found']);
        $this->page($id, $this->events(), seq: 1, token: $this->token(['acct' => 'ws-9']))->assertStatus(409)->assertExactJson(['refused' => 'account']);
        $this->page($id, $this->events(), seq: 1, token: $this->token(['mask' => false]))->assertStatus(409)->assertExactJson(['refused' => 'masking']);
        $this->page($id, $this->events(), seq: 1, token: $this->token(['test' => true]))->assertStatus(409)->assertExactJson(['refused' => 'test']);

        // The cache forgot (cleared, or another server's): the record still says whose it is.
        Cache::flush();
        $this->page($id, $this->events(), seq: 1, token: $this->token(['sub' => 'u-8']))->assertStatus(404);
        $this->page($id, $this->events(), seq: 1, token: $this->token())->assertNoContent();

        // A person with no account yet takes the token's, once.
        $late = $this->id();
        $this->page($late, $this->events(), token: $this->token(['acct' => null]))->assertNoContent();
        $this->page($late, $this->events(), seq: 1, token: $this->token(['acct' => 'ws-1']))->assertNoContent();
        $this->page($late, $this->events(), seq: 2, token: $this->token(['acct' => 'ws-9']))->assertStatus(409);
        $this->assertSame('ws-1', json_decode((string) Storage::disk('record')->get("mybeast-sessions/inbox/staging/{$late}/owner.json"), true)['acct']);
    }

    public function test_no_person_passes_a_masked_recording_on_as_nobody_s(): void
    {
        $this->with(['sends' => 'no_person', 'receive' => ['mask_required' => false]]);
        $sent = $this->collect();
        $id = $this->id();

        // Unmasked never leaves under no_person, whatever the app allows elsewhere.
        $this->page($this->id(), $this->events(), token: $this->token(['mask' => false]))->assertStatus(403)->assertExactJson(['refused' => 'mask-required']);
        $this->page($id, $this->events(), token: $this->token())->assertNoContent();
        Artisan::call('mybeast:sessions-forward');

        $relayed = $sent->getArrayCopy()[0];
        $claims = $this->claimsOf($relayed['query']['t']);
        $this->assertSame(['anon:'.$id, null, true], [$claims['sub'], $claims['acct'], $claims['mask']]);
        $this->assertSame('Mac OS X; Chrome/126', $relayed['agent']);
        $this->assertStringNotContainsString('u-7', (string) json_encode($relayed + ['claims' => $claims]));

        // At home the record says who it was.
        $this->assertSame('u-7', json_decode((string) Storage::disk('record')->get("mybeast-sessions/kept/staging/2026/12/01/{$id}/owner.json"), true)['sub']);
    }

    public function test_nothing_keeps_recordings_on_the_disk_and_calls_nobody(): void
    {
        // No address of the service and no secret at all: receiving needs neither when nothing leaves.
        $this->with(['sends' => 'nothing', 'url' => null, 'secret' => null]);
        Http::fake();
        $id = $this->id();

        $config = Sessions::clientConfig('u-7', consentAt: now()->subHour());
        $this->assertSame('http://localhost/mybeast/sessions', $config['url']);
        $this->page($id, $this->events(), token: $config['token'])->assertNoContent();

        $this->assertSame(0, Artisan::call('mybeast:sessions-forward'));
        $this->assertStringContainsString('Nothing leaves this server', Artisan::output());
        $this->assertCount(2, Storage::disk('record')->files("mybeast-sessions/kept/staging/2026/12/01/{$id}"));

        // Erasing is done at home, and is all there is to do.
        $this->assertSame(1, Sessions::eraseSubject('u-7'));
        $this->assertSame([], Storage::disk('record')->allFiles());
        $this->assertFalse(Sessions::journeyEnabled());
        Http::assertNothingSent();
    }

    public function test_what_the_service_will_never_take_is_kept_back_and_the_rest_goes_on(): void
    {
        $early = $this->id();
        $fine = $this->id();
        Http::fake(fn (Request $request) => str_contains($request->url(), $early)
            ? Http::response(['refused' => 'before-consent'], 403)
            : Http::response('', 204));

        $this->page($early, $this->events(), token: $this->token())->assertNoContent();
        $this->travel(1)->seconds();
        $this->page($fine, $this->events(), token: $this->token())->assertNoContent();

        Artisan::call('mybeast:sessions-forward');
        $this->assertStringContainsString('Passed on 1 chunk(s); 1 kept back for good; 0 wait.', Artisan::output());

        $kept = Storage::disk('record')->files("mybeast-sessions/kept/staging/2026/12/01/{$early}");
        $reason = array_values(array_filter($kept, fn (string $file): bool => str_ends_with($file, '.kept-back')));
        $this->assertCount(1, $reason);
        $this->assertSame('before-consent', Storage::disk('record')->get($reason[0]));
        $this->assertCount(0, array_filter(Storage::disk('record')->files("mybeast-sessions/kept/staging/2026/12/01/{$fine}"), fn (string $file): bool => str_ends_with($file, '.kept-back')));
    }

    public function test_an_answer_that_is_not_the_service_s_takes_no_chunk_and_keeps_none_back(): void
    {
        $answer = null;
        $followed = [];
        Http::fake(function (Request $request, array $options) use (&$answer, &$followed) {
            $followed[] = $options['allow_redirects'] ?? 'followed';

            return $answer();
        });
        $id = $this->id();
        $this->page($id, $this->events(), token: $this->token())->assertNoContent();
        $waiting = fn (): int => count(array_filter(Storage::disk('record')->files("mybeast-sessions/inbox/staging/{$id}"), fn (string $file): bool => str_ends_with($file, '.gz')));

        foreach ([
            // A gate in front of the service sends a stranger elsewhere; where that leads answers 200 to anything.
            'a redirect' => fn () => Http::response('', 302, ['Location' => 'https://elsewhere.example.test/']),
            'a page in its stead' => fn () => Http::response('<html>Welcome</html>', 200, ['Content-Type' => 'text/html']),
            // MYBEAST_SESSIONS_URL naming an address with no such door: its 404 says nothing of this recording.
            'another address' => fn () => Http::response(['message' => 'Not Found'], 404),
            'a yes of something else' => fn () => Http::response(['ok' => true], 200),
        ] as $case => $answer) {
            Artisan::call('mybeast:sessions-forward');
            $this->assertStringContainsString('Passed on 0 chunk(s); 0 kept back for good; 1 wait.', Artisan::output(), $case);
            $this->assertSame(1, $waiting(), $case);
        }

        // The door itself answers: the chunk goes, once.
        $answer = fn () => Http::response('', 204);
        Artisan::call('mybeast:sessions-forward');
        $this->assertStringContainsString('Passed on 1 chunk(s); 0 kept back for good; 0 wait.', Artisan::output());
        $this->assertSame(0, $waiting());
        $this->assertSame(array_fill(0, 5, false), $followed, 'A redirect is never followed: where it leads is not the service.');
    }

    public function test_with_the_line_cut_chunks_wait_and_go_in_the_order_they_came(): void
    {
        $cut = true;
        $took = [];
        Http::fake(function (Request $request) use (&$cut, &$took) {
            if ($cut) {
                throw new ConnectionException('cut');
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $took[] = (int) $query['seq'];

            return Http::response('', 204);
        });
        $id = $this->id();

        foreach ([0, 1, 2] as $seq) {
            $this->page($id, $this->events(), seq: $seq, token: $this->token())->assertNoContent();
            $this->travel(1)->seconds();
        }

        Artisan::call('mybeast:sessions-forward');
        $this->assertStringContainsString('Passed on 0 chunk(s); 0 kept back for good; 3 wait.', Artisan::output());
        $this->assertCount(3, array_filter(Storage::disk('record')->files("mybeast-sessions/inbox/staging/{$id}"), fn (string $file): bool => str_ends_with($file, '.gz')));

        $cut = false;
        Artisan::call('mybeast:sessions-forward');
        $this->assertSame([0, 1, 2], $took);
    }

    public function test_with_the_month_full_new_recordings_stop_at_this_app_and_open_ones_go_on(): void
    {
        $open = $this->id();
        $over = $this->id();
        Http::fake(fn (Request $request) => str_contains($request->url(), $over)
            ? Http::response(['refused' => 'monthly-limit'], 403)
            : Http::response('', 204));

        $this->page($open, $this->events(), token: $this->token())->assertNoContent();
        $this->page($over, $this->events(), token: $this->token(['sub' => 'u-8']))->assertNoContent();
        $this->page($over, $this->events(), seq: 1, token: $this->token(['sub' => 'u-8']))->assertNoContent();
        Artisan::call('mybeast:sessions-forward');
        $this->assertStringContainsString('Passed on 1 chunk(s); 2 kept back for good; 0 wait.', Artisan::output());

        // The recorder of a new recording is told what the service would have told it, and stops.
        $this->page($this->id(), $this->events(), token: $this->token(['sub' => 'u-9']))->assertStatus(403)->assertExactJson(['refused' => 'monthly-limit'])->assertHeader('Access-Control-Allow-Origin', self::SITE);
        $this->page($open, $this->events(), seq: 1, token: $this->token())->assertNoContent();

        // On the 1st it is a new month.
        Carbon::setTestNow(Carbon::parse('2027-01-01 00:00:05', 'UTC'));
        $this->page($this->id(), $this->events(), token: $this->token(['sub' => 'u-9']))->assertNoContent();
    }

    public function test_an_ended_plan_holds_everything_and_new_recordings_are_told(): void
    {
        Http::fake(['*' => Http::response(['message' => 'The subscription has ended.'], 402)]);
        $id = $this->id();

        $this->page($id, $this->events(), token: $this->token())->assertNoContent();
        Artisan::call('mybeast:sessions-forward');
        $this->assertStringContainsString('1 wait.', Artisan::output());

        $this->page($this->id(), $this->events(), token: $this->token())->assertStatus(402);
        $this->page($id, $this->events(), seq: 1, token: $this->token())->assertNoContent();

        // Asked again later: it may have been paid.
        $this->travel(11)->minutes();
        $this->page($this->id(), $this->events(), token: $this->token())->assertNoContent();
    }

    public function test_erasing_a_person_removes_their_recordings_here_and_stops_their_tabs(): void
    {
        Http::fake([
            'sessions.example.test/api/v1/subjects/u-7/recordings' => Http::response(['erased' => 5], 200),
            '*' => Http::response('', 204),
        ]);
        $theirs = $this->id();
        $waiting = $this->id();
        $anothers = $this->id();

        $this->page($theirs, $this->events(), token: $this->token())->assertNoContent();
        $this->page($anothers, $this->events(), token: $this->token(['sub' => 'u-8']))->assertNoContent();
        Artisan::call('mybeast:sessions-forward');
        $this->page($waiting, $this->events(), token: $this->token())->assertNoContent();

        // What is kept and what still waits, of that person alone; the service's own count comes back.
        $this->assertSame(5, Sessions::eraseSubject('u-7'));

        $left = implode("\n", Storage::disk('record')->allFiles());
        $this->assertStringNotContainsString($theirs, $left);
        $this->assertStringNotContainsString($waiting, $left);
        $this->assertStringContainsString($anothers, $left);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/api/v1/subjects/u-7/recordings'));

        // A tab of theirs still open is told to stop, as the service would tell it.
        $this->page($theirs, $this->events(), seq: 1, token: $this->token())->assertStatus(403)->assertExactJson(['refused' => 'erased']);
        $this->page($anothers, $this->events(), seq: 1, token: $this->token(['sub' => 'u-8']))->assertNoContent();
    }

    public function test_asked_for_and_not_on_the_pages_record_nothing_and_the_reason_is_said(): void
    {
        $this->with(['sends' => null]);
        $this->page($this->id(), $this->events(), token: 'x')->assertNotFound();
        $this->assertNull(Sessions::clientConfig(42, consentAt: now()), 'A page must not fall back to the service.');
        $this->assertFalse(Sessions::enabled());
        $this->assertStringContainsString('MYBEAST_SESSIONS_SENDS', (string) Sessions::receiving()->why());
        $this->assertSame(1, Artisan::call('mybeast:sessions-forward'));
        $this->assertStringContainsString('the pages record nothing', Artisan::output());

        $this->with(['record_disk' => null]);
        $this->assertStringContainsString('MYBEAST_SESSIONS_RECORD_DISK', (string) Sessions::receiving()->why());

        $this->with(['receive' => ['origins' => ['app.example.com']]]);
        $this->assertStringContainsString('MYBEAST_SESSIONS_RECEIVE_ORIGINS', (string) Sessions::receiving()->why());

        $this->with(['signing_key' => null]);
        $this->assertStringContainsString('MYBEAST_SESSIONS_SIGNING_KEY', (string) Sessions::receiving()->why());

        // It would name a folder on the record disk: never a path.
        $this->with(['environment' => '../production']);
        $this->assertStringContainsString('MYBEAST_SESSIONS_ENVIRONMENT', (string) Sessions::receiving()->why());
        $this->page($this->id(), $this->events(), token: 'x')->assertNotFound();

        $this->with(['secret' => null]);
        $this->assertStringContainsString('MYBEAST_SESSIONS_SECRET', (string) Sessions::receiving()->why());
    }

    public function test_a_setting_that_holds_something_back_needs_receiving_or_the_pages_record_nothing(): void
    {
        // A page that uploads straight to the service sends everything: without receiving, only `full` may.
        $this->with(['sends' => 'no_person', 'receive' => ['enabled' => false]]);
        $this->assertNull(Sessions::clientConfig(42, consentAt: now()));

        $this->with(['sends' => 'nothing', 'receive' => ['enabled' => false]]);
        $this->assertNull(Sessions::clientConfig(42, consentAt: now()));

        $this->with(['sends' => 'everything', 'receive' => ['enabled' => false]]);
        $this->assertNull(Sessions::clientConfig(42, consentAt: now()), 'A word that is none of the three sends nothing.');

        $this->with(['sends' => 'full', 'receive' => ['enabled' => false]]);
        $this->assertSame('https://sessions.example.test', Sessions::clientConfig(42, consentAt: now())['url']);
    }

    public function test_a_flood_of_one_recording_is_held(): void
    {
        $this->with(['receive' => ['per_minute' => ['recording' => 2, 'key' => 100]]]);
        $id = $this->id();

        $this->page($id, $this->events(), seq: 0, token: $this->token())->assertNoContent();
        $this->page($id, $this->events(), seq: 1, token: $this->token())->assertNoContent();
        $this->page($id, $this->events(), seq: 2, token: $this->token())->assertStatus(429);
        $this->page($this->id(), $this->events(), token: $this->token())->assertNoContent();
    }

    /** Boots the test's app again with these settings, and no others, over the defaults. @param  array<string, mixed>  $settings */
    private function with(array $settings): void
    {
        self::$settings = $settings;
        $this->refreshApplication();
        Storage::fake('record');
    }

    /**
     * A page's upload of one chunk.
     *
     * @param  list<array<string, mixed>>|string  $chunk  events, or the body as it is
     */
    private function page(string $recording, array|string $chunk, int $doc = 1, int $seq = 0, ?int $sent = null, ?string $token = null, ?string $origin = self::SITE, ?string $key = self::PUBLIC_KEY): TestResponse
    {
        $query = http_build_query(array_filter(['key' => $key, 't' => $token ?? $this->token(), 'doc' => $doc, 'seq' => $seq, 'sent' => $sent], fn (mixed $value): bool => $value !== null && $value !== ''));
        $server = ['CONTENT_TYPE' => 'text/plain', 'HTTP_USER_AGENT' => self::CHROME];

        if ($origin !== null) {
            $server['HTTP_ORIGIN'] = $origin;
        }

        return $this->call('POST', "/mybeast/sessions/v1/parts/{$recording}?{$query}", [], [], [], $server, is_string($chunk) ? $chunk : $this->gzip($chunk));
    }

    /** A token as this app signs one for a page: u-7 in ws-1, who said yes an hour ago, masked. @param  array<string, mixed>  $over */
    private function token(array $over = []): string
    {
        $now = Carbon::now()->getTimestamp();
        $claims = $over + ['sub' => 'u-7', 'acct' => 'ws-1', 'rec' => true, 'mask' => true, 'consent' => ($now - 3600) * 1000, 'test' => false];

        return (new TokenSigner(SigningKey::parse(self::SIGNING_KEY), self::PUBLIC_KEY))->sign(new ClientTokenClaims(
            subject: $claims['sub'],
            account: $claims['acct'],
            environment: 'staging',
            record: $claims['rec'],
            mask: $claims['mask'],
            consentAt: $claims['consent'],
            internal: false,
            test: $claims['test'],
            issuedAt: $now,
            expiresAt: $now + 1800,
        ));
    }

    /** A token's claims, its signature checked with this app's key and its time by the test's clock. @return array<string, mixed> */
    private function claimsOf(string $token): array
    {
        JWT::$timestamp = Carbon::now()->getTimestamp();

        try {
            return (array) JWT::decode($token, new Key(explode('.', self::SIGNING_KEY, 2)[1], 'HS256'));
        } finally {
            JWT::$timestamp = null;
        }
    }

    /** @return list<array<string, mixed>> rrweb events as a page would send them */
    private function events(?int $at = null): array
    {
        $at ??= Carbon::now()->getTimestampMs();

        return [
            ['type' => 4, 'timestamp' => $at, 'data' => ['href' => 'https://app.example.com/', 'width' => 1280, 'height' => 800]],
            ['type' => 2, 'timestamp' => $at + 1, 'data' => ['node' => ['type' => 0, 'childNodes' => [], 'id' => 1], 'initialOffset' => ['top' => 0, 'left' => 0]]],
        ];
    }

    /** @param  list<array<string, mixed>>  $events */
    private function gzip(array $events): string
    {
        return (string) gzencode((string) json_encode($events));
    }

    private function id(): string
    {
        return (string) Str::uuid();
    }

    /** The service takes every chunk; what it was sent is collected, in order. */
    private function collect(): ArrayObject
    {
        $sent = new ArrayObject;
        Http::fake(function (Request $request) use ($sent) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $sent->append([
                'url' => strtok($request->url(), '?'),
                'query' => $query,
                'body' => $request->body(),
                'authorization' => $request->header('Authorization')[0] ?? null,
                'agent' => $request->header('X-Relayed-Agent')[0] ?? null,
                'type' => $request->header('Content-Type')[0] ?? null,
            ]);

            return Http::response('', 204);
        });

        return $sent;
    }
}
