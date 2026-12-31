<?php

use App\Http\Middleware\ThrottleApiV1;
use App\Models\EinundzwanzigPleb;
use App\Support\ApiIdentity;
use App\Support\NostrAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpClientFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Mdanter\Ecc\Crypto\Signature\SchnorrSignature;
use ParagonIE\CipherSweet\CipherSweet;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use swentel\nostr\Event\Event;
use swentel\nostr\Key\Key;
use swentel\nostr\Sign\Sign;
use Tests\Engine\EngineTestCase;
use Tests\Support\CheapBlindIndexCrypto;
use Tests\Support\RelayTripwire;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "uses()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/*
| tests/Engine is in no testsuite of phpunit.xml and therefore not part of
| `php artisan test`: it needs a real database engine, which
| scripts/test-engine.sh provides. Its base class refuses to touch any other
| database (see Tests\Engine\EngineTestCase).
*/
pest()->extend(EngineTestCase::class)->in('Engine');

/*
|--------------------------------------------------------------------------
| Test Impact Analysis
|--------------------------------------------------------------------------
|
| TIA replays cached results for tests unaffected by the current change and
| re-runs the rest. Deliberately NOT calling ->locally() or ->always():
| both auto-enable TIA for every run (locally() only skips it in CI —
| see Environment::LOCAL check in vendor/pestphp/pest/src/Plugins/Tia.php,
| handleArguments()/isEnabledForRun()), so either one would make even a
| bare `./vendor/bin/pest --compact` run in TIA mode. TIA stays strictly
| opt-in via the explicit `--tia` CLI flag. "filtered()" actually narrows
| the selection instead of only skipping replay — applies whenever --tia
| is passed.
|
| Most PHP source changes are resolved precisely by TIA's own coverage
| graph — no watch() pattern is needed or wanted for them, since a pattern
| can only broaden the selection back towards "whole directory", undoing
| the graph's precision. Verified empirically (--tia --fresh, then a real
| behavioural edit + `./vendor/bin/pest --tia`, reverted after each probe):
| app/Livewire, app/Policies, app/Http/Controllers/Nostr and
| config/einundzwanzig/config.php are all resolved to the exact dependent
| test file(s) by the graph alone.
|
| The two exceptions below exist because some source files never execute a
| single line during any test run (e.g. an Eloquent relation method nobody
| calls directly, only via the query builder) and so never enter the
| coverage graph. Unlike app/Policies, app/Providers, etc., "app/Models"
| and "app/Auth" are not covered by Pest's own sibling-directory fallback
| (see WatchDefaults and Graph::usesSiblingHeuristicForUnknownPhp() in
| vendor/pestphp/pest), so an edit to such a file would otherwise select
| zero affected tests. Confirmed live: a behavioural edit to
| app/Models/Vote.php::einundzwanzigPleb() and to
| app/Auth/NostrUserProvider.php::retrieveById() each produced an EMPTY
| affected set under --tia before these patterns were added.
|
| The target is the whole test path, not a single subdirectory: a given
| Model or Auth class is exercised from wherever it happens to be used
| (e.g. App\Models\Vote is asserted against from Policies, Livewire and
| rate-limiting tests alike), so a narrower target would just trade one
| blind spot for another.
|
| No ->baselined() on purpose. It fetches a dependency graph recorded by CI
| so a team can share one instead of each machine building its own — and it
| is wired specifically to GitHub Actions: BaselineSync expects a workflow
| named tia-baseline.yml producing an artifact "pest-tia-baseline" and pulls
| it via the `gh` CLI. This repo has no CI at all (no .github/, deployment
| runs through Forge), and the locally recorded graph already delivers the
| full ~22-25x replay speedup. Revisit only if CI is introduced.
|
| One trap worth knowing: TIA does NOT follow the symlinked sibling package
| vendor/einundzwanzig/group. An edit over in einundzwanzig-group selects
| zero affected tests here, so --tia would report a green replay that never
| exercised the change. Cause is a symlink/realpath mismatch between PHPUnit
| and Pest that no config in this repo fixes; use --no-tia (or a full run)
| while working on that package.
|
*/

pest()->tia()
    ->filtered()
    ->watch([
        'app/Models/**/*.php' => 'tests',
        'app/Auth/**/*.php' => 'tests',
    ]);

/*
|--------------------------------------------------------------------------
| Outgoing HTTP
|--------------------------------------------------------------------------
|
| A forgotten Http::fake() does not fail a test — the request simply leaves
| the machine, and the only symptom is a slow test. That is not a hypothetical
| here: phpunit.xml blanks NOSTR_RELAY and NOSTR_PROFILE_RELAYS but says
| nothing about BTC_PAY_BASE_URL, so config/services.php:42 falls back to
| https://pay.einundzwanzig.space and an unfaked BtcPayClient call in a test
| run reaches the association's live payment provider.
| preventStrayRequests() turns that into a StrayRequestException naming the
| offending URL, i.e. into a red test.
|
| A beforeEach, not one call at the top of this file: the flag is instance
| state on Illuminate\Http\Client\Factory ($preventStrayRequests, handed to
| every PendingRequest in createPendingRequest()), and that Factory comes from
| the container which Laravel's TestCase rebuilds for every single test. A
| top-level call would arm one throwaway instance and nothing after it.
|
| Scoped to Feature for the same reason RefreshDatabase is: tests/Unit runs on
| plain PHPUnit\Framework\TestCase with no application behind it, so the Http
| facade has no root there — arming it would fail, and nothing can reach the
| facade anyway.
|
| The rebinding() callback closes the one hole the flag has. Three test files
| call Http::swap(new Factory) to install a fake that WINS over an earlier one
| (fakes are appended and the first match answers — see hardFakeInvoice() in
| tests/Feature/BtcPayWebhookHardeningTest.php), and a freshly constructed
| Factory is unarmed. Facade::swap() routes through Container::instance(),
| which fires rebound() for an already bound abstract, so re-arming there
| covers every swap including ones written later — five call sites patched by
| hand would leave a sixth to slip through unnoticed.
|
| Two things it cannot cover on its own. The Nostr relays are the first:
| swentel\nostr\Relay\Relay opens its own WebSocket and never touches this
| facade, which is why phpunit.xml blanks the relay URLs instead. The second is
| a call site that swallows the exception — StrayRequestException is a
| RuntimeException, so the catch(Throwable) in ReconcileBtcPayInvoices (and the
| catch(\Exception) the NIP-05 lookup had before Nip05Directory, which catches
| only ConnectionException) turn a refused request back into the empty result
| they return for a failed one, and the test stays green. That is
| not theoretical: three profile tests were fetching the association's
| nostr.json for real, and the guard alone would not have exposed a single one
| of them (see the beforeEach in
| tests/Feature/Livewire/Association/ProfileTest.php). Arming this switch is
| therefore worth exactly what it says and no more — it stops the request, it
| does not always report it.
|
| tests/Feature/HttpStrayRequestTest.php proves all of this by effect.
|
| The layouts render @googlefonts, and spatie/laravel-google-fonts downloads
| the CSS on the first render unless storage/app/public/fonts (ignored by
| git) already holds it. Its fallback (a plain <link> to Google) is switched
| on by `! env('APP_DEBUG')`, so with a local .env that sets APP_DEBUG=true a
| fresh checkout threw the refused download as a 500 on every full-page test:
| 28 red tests in a new worktree, green in one that had cached the fonts.
| The fallback is pinned on here, as it is in production, so the outcome no
| longer depends on .env or on what an earlier run left on disk.
|
*/

pest()->beforeEach(function (): void {
    config(['google-fonts.fallback' => true]);
    Http::preventStrayRequests();

    app()->rebinding(
        HttpClientFactory::class,
        fn ($app, HttpClientFactory $factory) => $factory->preventStrayRequests(),
    );
})->in('Feature');

/*
|--------------------------------------------------------------------------
| Blind index cost
|--------------------------------------------------------------------------
|
| Every saved member computes the slow blind index of its e-mail, Argon2id at
| 64 MiB (about 35 ms), whether or not it has an address. Tests\Support\
| CheapBlindIndexCrypto runs the same construction at libsodium's minimum
| cost, the way phpunit.xml sets BCRYPT_ROUNDS=4. The engine is rebuilt for
| each test, and the model's cached encrypted row with it, so no test holds
| an engine of another test's container.
|
| tests/Engine is left out on purpose: the suite against the real database
| engine keeps the production backend.
|
*/

pest()->beforeEach(function (): void {
    config([
        'ciphersweet.backend' => 'custom',
        'ciphersweet.backends.custom' => CheapBlindIndexCrypto::class,
    ]);
    app()->forgetInstance(CipherSweet::class);
    EinundzwanzigPleb::$cipherSweetEncryptedRow = null;
})->in('Feature');

/*
|--------------------------------------------------------------------------
| Relays
|--------------------------------------------------------------------------
|
| The second half of "no test leaves the machine". Http::preventStrayRequests()
| cannot see a relay: swentel\nostr\Relay\Relay opens its own WebSocket. Blank
| relay URLs in phpunit.xml only cover code that reads them — the vendor's
| NIP-17 path dials hard-wired public relays whatever the configuration says.
|
| The shadow file must be loaded before the first WebSocket dial of the
| process, so it is required here and not from a test. See its header for why
| a function in the vendor's namespace intercepts the vendor's sockets.
|
| The check after each test is the part that makes the guard report instead of
| merely refuse: the vendor and three places in this application catch the
| refusal and carry on with an empty result. Tests\Support\RelayTripwire
| explains the layers; tests/Feature/RelayStrayConnectionTest.php proves them.
|
| tests/Unit has no application to bind a transport in, but a unit test of
| event-building code can still wander into the vendor's network path, so the
| socket ledger is checked there too.
|
*/

require_once __DIR__.'/Support/phrity-net-socket-shadow.php';

pest()
    ->beforeEach(fn () => RelayTripwire::arm(app()))
    ->afterEach(fn () => RelayTripwire::assertNothingAttempted())
    ->in('Feature', 'Engine');

pest()
    ->beforeEach(fn () => RelayTripwire::reset())
    ->afterEach(fn () => RelayTripwire::assertNothingAttempted())
    ->in('Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

/*
| toBeNostrHexKey(): a NIP-01 pubkey/id/sig must be exactly 64 lowercase hex
| characters. toBeHexadecimal() alone accepts uppercase A-F (it wraps
| ctype_xdigit()), which NIP-01 forbids — the trailing toMatch() keeps the
| lowercase-only guarantee that toHaveLength()+toBeHexadecimal() would lose.
*/
expect()->extend('toBeNostrHexKey', function () {
    return $this->toHaveLength(64)->toBeHexadecimal()->toMatch('/^[0-9a-f]+$/');
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/** Expected fee year in Germany, independent of PHP's UTC default. */
function testFeeYear(): int
{
    return now('Europe/Berlin')->year;
}

/**
 * A freshly generated nostr private key, always 64 hex characters.
 *
 * `Key::generatePrivateKey()` returns `BN::toString('hex')`, which drops leading
 * zero bytes: roughly one key in 400 comes back 62 characters long. That used to
 * pass unnoticed, but `paragonie/ecc` v2.6.0 added a length check to
 * `SchnorrSigner::sign()` ("Private key must be a 32-byte hex string"), so an
 * unpadded key now throws — turning every signing helper below into a test that
 * fails a fraction of a percent of the time.
 *
 * Left-padding restores the 32-byte form without changing the key's value, so the
 * derived pubkey and signature are the ones the short string always meant.
 */
function testPrivateKey(): string
{
    return str_pad((new Key)->generatePrivateKey(), 64, '0', STR_PAD_LEFT);
}

/**
 * Build a NIP-42-style kind-22242 login event signed with a freshly generated
 * keypair. Returns the signed event as the plain array that the frontend
 * dispatches to Livewire (post-JSON round-trip), plus the pubkey for assertions.
 *
 * Lives here rather than in a single test file because more than one suite
 * needs a genuinely signed login: the auth tests themselves, and every test
 * that has to reach the state "logged in the way a real browser does".
 *
 * Pass `$privkey` to sign a second, different challenge with the same identity —
 * that is what a returning member's browser does on the next login. Pass
 * `$tags` to replace the default `challenge` + `u` pair, e.g. to sign the
 * NIP-42 relay AUTH form of the same challenge.
 *
 * @return array{event: array<string, mixed>, pubkey: string, privkey: string}
 */
function makeSignedLoginEvent(string $challenge, ?int $createdAt = null, ?string $privkey = null, ?array $tags = null): array
{
    $key = new Key;
    $privkey ??= testPrivateKey();
    $pubkey = $key->getPublicKey($privkey);

    $event = new Event;
    $event->setKind(22242);
    $event->setCreatedAt($createdAt ?? time());
    $event->setTags($tags ?? [['challenge', $challenge], ['u', NostrAuth::loginUrl()]]);
    $event->setContent('');

    (new Sign)->signEvent($event, $privkey);

    $array = $event->toArray();

    // Match the shape produced by JSON.parse(JSON.stringify(signedEvent)) in
    // nostrLogin.js — plain arrays, integer kind/created_at, string sig/id.
    return [
        'event' => [
            'id' => $array['id'],
            'pubkey' => $array['pubkey'],
            'created_at' => $array['created_at'],
            'kind' => $array['kind'],
            'tags' => $array['tags'],
            'content' => $array['content'],
            'sig' => $array['sig'],
        ],
        'pubkey' => $pubkey,
        'privkey' => $privkey,
    ];
}

/**
 * Build a NIP-98 kind-27235 HTTP-Auth event, signed with a freshly generated
 * keypair unless `$privkey` is passed.
 *
 * Deliberately a SECOND helper rather than a parameter on
 * makeSignedLoginEvent(): that one builds a kind-22242 login event bound to a
 * session challenge, the P1 auth tests depend on its exact shape, and the two
 * events share nothing but the signing call. Widening the login helper would
 * couple two mechanisms that P3 went out of its way to keep apart.
 *
 * The event is returned unencoded so a test can tamper with any single field
 * before handing it to nip98Header(). A random `nonce` tag keeps two events
 * for the same URL, method and second from colliding into one id — which the
 * replay lock would (correctly) reject; real signers face the same problem.
 *
 * @return array{event: array<string, mixed>, pubkey: string, privkey: string, header: string}
 */
function makeNip98Event(
    string $url,
    string $method = 'GET',
    ?string $body = null,
    ?int $createdAt = null,
    ?string $privkey = null,
    int $kind = 27235,
): array {
    $key = new Key;
    $privkey ??= testPrivateKey();
    $pubkey = $key->getPublicKey($privkey);

    $tags = [
        ['u', $url],
        ['method', strtoupper($method)],
        ['nonce', bin2hex(random_bytes(8))],
    ];

    if ($body !== null && $body !== '') {
        $tags[] = ['payload', hash('sha256', $body)];
    }

    $event = new Event;
    $event->setKind($kind);
    $event->setCreatedAt($createdAt ?? time());
    $event->setTags($tags);
    $event->setContent('');

    (new Sign)->signEvent($event, $privkey);

    $array = $event->toArray();

    $normalized = [
        'id' => $array['id'],
        'pubkey' => $array['pubkey'],
        'created_at' => $array['created_at'],
        'kind' => $array['kind'],
        'tags' => $array['tags'],
        'content' => $array['content'],
        'sig' => $array['sig'],
    ];

    return [
        'event' => $normalized,
        'pubkey' => $pubkey,
        'privkey' => $privkey,
        'header' => nip98Header($normalized),
    ];
}

/**
 * Wrap an event array in the `Authorization: Nostr <base64(JSON)>` form.
 *
 * @param  array<string, mixed>  $event
 */
function nip98Header(array $event): string
{
    return 'Nostr '.base64_encode(json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * A NIP-98 event whose pubkey is spelled in UPPERCASE hex and which is
 * nevertheless cryptographically valid end to end.
 *
 * Built by hand rather than through swentel's Event, because that class
 * derives the pubkey from the private key and always emits it lowercase. The
 * id is computed over the serialised payload exactly as NIP-01 prescribes —
 * including the uppercase pubkey string — and then signed, so `Event::verify()`
 * accepts it: the id matches its own payload and the Schnorr verifier does not
 * care about hex case.
 *
 * That is precisely why case has to be rejected explicitly: one private key
 * would otherwise yield arbitrarily many valid identities, each with its own
 * rate-limiter bucket.
 *
 * @return array{event: array<string, mixed>, pubkey: string, privkey: string, header: string}
 */
function makeUppercasePubkeyNip98Event(string $url, ?string $privkey = null, string $method = 'GET'): array
{
    $key = new Key;
    $privkey ??= testPrivateKey();
    $pubkey = strtoupper($key->getPublicKey($privkey));

    $tags = [
        ['u', $url],
        ['method', strtoupper($method)],
        ['nonce', bin2hex(random_bytes(8))],
    ];
    $createdAt = time();

    $serialized = json_encode(
        [0, $pubkey, $createdAt, 27235, $tags, ''],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    $id = hash('sha256', $serialized);

    $event = [
        'id' => $id,
        'pubkey' => $pubkey,
        'created_at' => $createdAt,
        'kind' => 27235,
        'tags' => $tags,
        'content' => '',
        'sig' => (new SchnorrSignature)->sign($privkey, $id)['signature'],
    ];

    return [
        'event' => $event,
        'pubkey' => $pubkey,
        'privkey' => $privkey,
        'header' => nip98Header($event),
    ];
}

/**
 * Register the placeholder routes the api.v1 middleware group is tested
 * against.
 *
 * P3 builds the auth layer, not the surface — the real /api/v1 endpoints are
 * P4. Rather than shipping a production endpoint nobody asked for, the tests
 * register their own. They are attached to BOTH the framework's `api` group
 * and `api.v1`, which is exactly what a route declared in routes/api.php with
 * `->middleware('api.v1')` will get: the prepended ThrottleRequests:api from
 * bootstrap/app.php first, then VerifyApiClient, VerifyNip98 and
 * ThrottleRequests:api-v1. The chain is therefore the real one, not a
 * hand-assembled imitation — ApiV1RouteWiringTest asserts as much by proving
 * both the outer throttle headers and the inner 401 are present.
 *
 * The handler writes to the database on purpose: it makes "the client key is
 * checked BEFORE any data operation" an observable fact rather than a claim
 * about middleware order.
 */
function registerApiV1TestRoutes(): void
{
    Route::prefix('api')->middleware(['api', 'api.v1'])->group(function () {
        Route::match(['get', 'post'], '/v1/_ping', function (Request $request) {
            $pubkey = ApiIdentity::pubkey($request);

            EinundzwanzigPleb::query()->firstOrCreate(
                ['pubkey' => $pubkey],
                ['npub' => (new Key)->convertPublicKeyToBech32($pubkey)]
            );

            return response()->json([
                'client' => ApiIdentity::client($request),
                'pubkey' => $pubkey,
            ]);
        })->name('api.v1.test.ping');

        Route::post('/v1/_ping/{pubkey}', fn (Request $request) => response()->json([
            'pubkey' => ApiIdentity::pubkey($request),
        ]))->name('api.v1.test.ping-subject');

        Route::post('/v1/_ping-invoice', fn (Request $request) => response()->json([
            'pubkey' => ApiIdentity::pubkey($request),
        ]))
            ->middleware(ThrottleApiV1::class.':api-v1-invoice')
            ->name('api.v1.test.ping-invoice');
    });
}

/**
 * The absolute URL a NIP-98 event must be signed for.
 *
 * Built with url() rather than hardcoded: the test client derives the request
 * URL from APP_URL too, and APP_URL differs per machine (":8000" locally).
 * A literal here would make the `u` comparison pass or fail depending on
 * whose checkout it runs in.
 */
function apiV1PingUrl(string $suffix = ''): string
{
    return url('/api/v1/_ping'.$suffix);
}

/**
 * Sign and send a GET to a real /api/v1 route the way a third-party client
 * would: client key in `X-Api-Key`, a freshly signed kind-27235 event in
 * `Authorization`.
 *
 * `$path` may carry a query string — it has to travel into the `u` tag as well
 * as into the request, because Nip98::expectedUrl() builds the signed URL from
 * the origin plus the full request URI. Signing the bare path and requesting
 * the one with the query would fail on `url_mismatch`, i.e. for a reason no
 * test here is about.
 *
 * `created_at` comes from now() rather than time() so the helper survives
 * travelTo(): the freshness window is measured against Carbon's clock, and a
 * real timestamp inside a test that has travelled a year would be refused as
 * stale before the endpoint was ever reached.
 *
 * Sent with get() and an Accept header, NOT with getJson(): getJson() encodes
 * its (empty) data array and ships a body of "[]". Nip98::carriesInput() then
 * correctly reports that the request carries something, demands the `payload`
 * tag over those two bytes, and every case here would fail on
 * `payload_mismatch` — green or red for a reason that has nothing to do with
 * what is being tested. A real client's GET has no body either.
 *
 * @return array{response: TestResponse, pubkey: string, privkey: string}
 */
function apiV1SignedGet(string $path, string $clientKey, ?string $privkey = null): array
{
    $signed = makeNip98Event(
        url($path),
        'GET',
        createdAt: now()->timestamp,
        privkey: $privkey,
    );

    $response = test()->withHeaders([
        'X-Api-Key' => $clientKey,
        'Authorization' => $signed['header'],
        'Accept' => 'application/json',
    ])->get($path);

    return [
        'response' => $response,
        'pubkey' => $signed['pubkey'],
        'privkey' => $signed['privkey'],
    ];
}

/**
 * The writing counterpart of apiV1SignedGet(): sign and send a POST or DELETE
 * to a real /api/v1 route the way a third-party client would.
 *
 * The body is encoded ONCE and the `payload` tag is built over exactly those
 * bytes, because that is what the signature covers — `Nip98::assertPayload()`
 * hashes the raw body, not the parsed array, and two different byte strings
 * can parse to the same array. `json()` re-encodes the same array with the
 * same flags, so what is signed and what is sent are byte-identical.
 *
 * `$body === null` means a request with NO body at all, which is what a client
 * sends to `/invoice`, `/refresh` and `DELETE /me`. It has to go through
 * post()/delete() rather than postJson()/deleteJson(): those encode their
 * (empty) data array and ship a body of "[]", whereupon carriesInput() quite
 * correctly demands a `payload` tag over those two bytes and every such test
 * fails on `payload_mismatch` instead of on what it was written to prove.
 *
 * @param  array<string, mixed>|null  $body
 * @return array{response: TestResponse, pubkey: string, privkey: string}
 */
function apiV1SignedRequest(
    string $method,
    string $path,
    string $clientKey,
    ?string $privkey = null,
    ?array $body = null,
): array {
    $method = strtoupper($method);
    $content = $body === null ? null : json_encode($body);

    $signed = makeNip98Event(
        url($path),
        $method,
        $content,
        createdAt: now()->timestamp,
        privkey: $privkey,
    );

    $request = test()->withHeaders([
        'X-Api-Key' => $clientKey,
        'Authorization' => $signed['header'],
        'Accept' => 'application/json',
    ]);

    $response = match (true) {
        $body !== null => $request->json($method, $path, $body),
        $method === 'DELETE' => $request->delete($path),
        default => $request->post($path),
    };

    return [
        'response' => $response,
        'pubkey' => $signed['pubkey'],
        'privkey' => $signed['privkey'],
    ];
}

/**
 * Store a small WebP in the pleb's description-images collection, the way the
 * upload component leaves it, without going through the component. Callers
 * fake the `private` disk first.
 */
function storeDescriptionImage(EinundzwanzigPleb $pleb): Media
{
    $path = tempnam(sys_get_temp_dir(), 'descimg').'.webp';
    $image = imagecreatetruecolor(4, 4);
    imagewebp($image, $path);

    return $pleb->addMedia($path)->toMediaCollection(EinundzwanzigPleb::DESCRIPTION_IMAGES);
}
