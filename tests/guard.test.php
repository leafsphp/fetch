<?php

use Leaf\Fetch;
use Leaf\UrlBlockedException;
use Leaf\UrlGuard;

/**
 * The shared test list from the Shield repo (guard/vectors.json). Every
 * implementation of the guard, in any language, answers these the same way.
 */
function guardVectors(): array
{
    return json_decode(file_get_contents(__DIR__ . '/fixtures/guard-vectors.json'), true);
}

function guardVectorOptions(): array
{
    $vectors = guardVectors();

    return [
        'ports' => $vectors['config']['ports'],
        'ownHosts' => $vectors['config']['own_hosts'],
        'allow' => $vectors['config']['allow_hosts'],
        'resolver' => fn ($host) => $vectors['dns'][$host] ?? [],
        'log' => false,
    ];
}

// the echo server is a local address on an unusual port, so tests that
// really call it have to let both through
function localGuard(array $extra = []): array
{
    return array_merge([
        'ports' => [FETCH_TEST_PORT],
        'allow' => ['127.0.0.1', 'localhost'],
        'log' => false,
    ], $extra);
}

dataset('guard vectors', function () {
    foreach (guardVectors()['cases'] as $case) {
        yield $case['note'] . ' → ' . $case['reason'] => [$case['url'], $case['reason'], $case['allow']];
    }
});

test('the guard answers the shared test list', function (string $url, string $reason, bool $allow) {
    $verdict = UrlGuard::check($url, guardVectorOptions());

    expect($verdict['reason'])->toBe($reason);
    expect($verdict['allowed'])->toBe($allow);
})->with('guard vectors');

test('an allowed url is rebuilt and pinned to the address that was checked', function () {
    $verdict = UrlGuard::check('HTTPS://Public.Example.Test./hooks?id=1#frag', guardVectorOptions());

    expect($verdict['url'])->toBe('https://public.example.test/hooks?id=1');
    expect($verdict['pin'])->toBe('public.example.test:443:93.184.216.34');
});

test('the host of the current request counts as an own host', function () {
    $_SERVER['HTTP_HOST'] = 'public.example.test:443';

    $verdict = UrlGuard::check('https://public.example.test/admin', guardVectorOptions());

    unset($_SERVER['HTTP_HOST']);

    expect($verdict['reason'])->toBe(UrlGuard::OWN_HOST);
});

test('every refusal is handed to onBlock without the path or query', function () {
    $seen = [];

    UrlGuard::check('http://169.254.169.254/latest/meta-data/?token=secret', [
        'log' => false,
        'onBlock' => function ($verdict) use (&$seen) {
            $seen[] = $verdict;
        },
    ]);

    expect($seen)->toHaveCount(1);
    expect($seen[0]['reason'])->toBe(UrlGuard::BLOCKED_ADDRESS);
    expect($seen[0]['host'])->toBe('169.254.169.254');
    expect(json_encode($seen[0]))->not->toContain('secret');
});

test('requests are not guarded unless you ask', function () {
    $res = fetch(serverUrl('/echo'));

    expect($res->status)->toBe(200);
});

test('a guarded request refuses a local address', function () {
    fetch(['url' => serverUrl('/echo'), 'guard' => ['ports' => [FETCH_TEST_PORT], 'log' => false]]);
})->throws(UrlBlockedException::class, 'blocked_address');

test('a guarded request refuses an unusual port', function () {
    fetch(['url' => serverUrl('/echo'), 'guard' => ['log' => false]]);
})->throws(UrlBlockedException::class, 'bad_port');

test('a guarded request goes through when the host is allowed', function () {
    $res = fetch(['url' => serverUrl('/echo'), 'guard' => localGuard()]);

    expect($res->status)->toBe(200);
    expect($res->data->path)->toBe('/echo');
});

test('guard can be turned on for every request with config', function () {
    Fetch::config(['guard' => ['log' => false]]);

    try {
        fetch(serverUrl('/echo'));
        $reason = 'not refused';
    } catch (UrlBlockedException $e) {
        $reason = $e->reason;
    } finally {
        Fetch::config(['guard' => false]);
    }

    expect($reason)->toBe(UrlGuard::BAD_PORT);
});

test('a guarded request follows a redirect that passes the check', function () {
    $res = fetch(['url' => serverUrl('/redirect'), 'guard' => localGuard()]);

    expect($res->status)->toBe(200);
    expect($res->data->path)->toBe('/echo');
});

test('a guarded request refuses a redirect to the cloud metadata address', function () {
    fetch([
        'url' => serverUrl('/redirect-to'),
        'params' => ['to' => 'http://169.254.169.254:' . FETCH_TEST_PORT . '/latest/meta-data/'],
        'guard' => localGuard(),
    ]);
})->throws(UrlBlockedException::class, 'blocked_address');

test('a guarded request refuses a redirect to another scheme', function () {
    fetch([
        'url' => serverUrl('/redirect-to'),
        'params' => ['to' => 'file:///etc/passwd'],
        'guard' => localGuard(),
    ]);
})->throws(UrlBlockedException::class, 'bad_scheme');

test('a guarded request stops after maxRedirects', function () {
    fetch([
        'url' => serverUrl('/redirect-to'),
        'params' => ['to' => '/redirect-to?to=/redirect-to'],
        'maxRedirects' => 1,
        'guard' => localGuard(),
    ]);
})->throws(Exception::class, 'redirects followed');

test('credentials are not carried to a different host on redirect', function () {
    $res = fetch([
        'url' => serverUrl('/redirect-to'),
        'params' => ['to' => 'http://localhost:' . FETCH_TEST_PORT . '/echo'],
        'headers' => ['Authorization' => 'Bearer keep-me-home', 'X-Trace' => 'abc'],
        'guard' => localGuard(['resolver' => fn () => ['127.0.0.1']]),
    ]);

    expect($res->status)->toBe(200);
    expect($res->data->headers)->not->toHaveKey('authorization');
    expect($res->data->headers->{'x-trace'})->toBe('abc');
});

test('credentials stay when a redirect keeps the same host', function () {
    $res = fetch([
        'url' => serverUrl('/redirect'),
        'headers' => ['Authorization' => 'Bearer keep-me-home'],
        'guard' => localGuard(),
    ]);

    expect($res->data->headers->authorization)->toBe('Bearer keep-me-home');
});

test('a POST that is redirected with 303 is followed as a GET', function () {
    $res = fetch([
        'method' => 'POST',
        'url' => serverUrl('/redirect-to'),
        'params' => ['to' => '/echo', 'status' => 303],
        'data' => ['a' => 1],
        'guard' => localGuard(),
    ]);

    expect($res->data->method)->toBe('GET');
});

test('a POST that is redirected with 307 stays a POST', function () {
    $res = fetch([
        'method' => 'POST',
        'url' => serverUrl('/redirect-to'),
        'params' => ['to' => '/echo', 'status' => 307],
        'data' => ['a' => 1],
        'guard' => localGuard(),
    ]);

    expect($res->data->method)->toBe('POST');
    expect($res->data->json->a)->toBe(1);
});

test('a guarded request with maxRedirects 0 hands back the redirect itself', function () {
    $res = fetch(['url' => serverUrl('/redirect'), 'maxRedirects' => 0, 'guard' => localGuard()]);

    expect($res->status)->toBe(302);
});
