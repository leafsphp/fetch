<?php

use Leaf\Fetch;
use Leaf\ResponseBlockedException;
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

dataset('guard excerpts', function () {
    foreach (guardVectors()['excerpts'] as $case) {
        yield $case['note'] => [$case['hex'], $case['limit'], $case['expected']];
    }
});

test('the excerpt of an answer matches the shared test list', function (string $hex, int $limit, string $expected) {
    expect(UrlGuard::excerpt(hex2bin($hex), $limit))->toBe($expected);
})->with('guard excerpts');

dataset('guard answers', function () {
    foreach (guardVectors()['answers'] as $case) {
        yield $case['note'] . ' → ' . $case['reason'] => [$case];
    }
});

test('a guarded request reads an answer under the shared limits', function (array $case) {
    $send = $case['send'];
    $reason = 'ok';
    $res = null;

    try {
        $res = fetch([
            'url' => serverUrl('/answer'),
            'params' => [
                'bytes' => $send['bytes'],
                'declare' => empty($send['declare_length']) ? 0 : 1,
                'gzip' => empty($send['gzip']) ? 0 : 1,
                'wait' => $send['wait_seconds'] ?? 0,
                'between' => $send['seconds_between_bytes'] ?? 0,
            ],
            'rawResponse' => true,
            'guard' => localGuard(['maxBytes' => $case['max_bytes'], 'maxSeconds' => $case['max_seconds']]),
        ]);
    } catch (ResponseBlockedException $error) {
        $reason = $error->reason;
    }

    expect($reason)->toBe($case['reason']);

    if ($reason === 'ok' && !empty($send['gzip'])) {
        // handed back as it arrived: still gzip, and nowhere near its expanded size
        expect(substr($res->data, 0, 2))->toBe("\x1f\x8b");
        expect(strlen($res->data))->toBeLessThan($case['max_bytes']);
    } elseif ($reason === 'ok') {
        expect(strlen($res->data))->toBe($send['bytes']);
    }
})->with('guard answers');

test('an answer cut off for size is a UrlBlockedException and reaches onBlock', function () {
    $seen = null;

    try {
        fetch([
            'url' => serverUrl('/answer?bytes=5000&secret=abc'),
            'guard' => localGuard(['maxBytes' => 100, 'onBlock' => function ($verdict) use (&$seen) {
                $seen = $verdict;
            }]),
        ]);
    } catch (UrlBlockedException $error) {
        expect($error)->toBeInstanceOf(ResponseBlockedException::class);
        expect($error->getMessage())->not->toContain('secret');
    }

    expect($seen['reason'])->toBe('response_too_large');
    expect($seen['host'])->toBe('127.0.0.1');
    expect($seen['allowed'])->toBeFalse();
});

test('the default cap is 1 MiB and the default deadline is 30 seconds', function () {
    expect(UrlGuard::limits())->toBe(['maxBytes' => 1048576, 'maxSeconds' => 30]);
});

test('a request that sets its own timeout keeps it under the guard', function () {
    $started = microtime(true);

    try {
        fetch(['url' => serverUrl('/answer?bytes=5&wait=4'), 'timeout' => 1, 'guard' => localGuard(['maxSeconds' => 20])]);
    } catch (ResponseBlockedException $error) {
        expect($error->reason)->toBe('response_too_slow');
    }

    expect(microtime(true) - $started)->toBeLessThan(3);
});

test('a guarded request keeps no cookies from an answer', function () {
    $jar = tempnam(sys_get_temp_dir(), 'fetch-jar');
    $options = ['url' => serverUrl('/set-cookie'), 'curl' => [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar], 'guard' => localGuard()];

    fetch($options);
    $second = fetch($options);

    expect($second->data->cookie)->toBeNull();
    expect(trim((string) @file_get_contents($jar)))->toBe('');

    @unlink($jar);
});

test('an unguarded request is not capped', function () {
    $res = fetch(['url' => serverUrl('/answer?bytes=3000000'), 'rawResponse' => true]);

    expect(strlen($res->data))->toBe(3000000);
});

test('limits apply to guarded requests that run together', function () {
    $caught = null;

    try {
        Fetch::all([
            ['url' => serverUrl('/answer?bytes=10'), 'guard' => localGuard(['maxBytes' => 100])],
            ['url' => serverUrl('/answer?bytes=5000'), 'guard' => localGuard(['maxBytes' => 100])],
        ]);
    } catch (ResponseBlockedException $error) {
        $caught = $error->reason;
    }

    expect($caught)->toBe('response_too_large');
});

test('the excerpt of an answer fetch already decoded is its JSON', function () {
    $res = fetch(['url' => serverUrl('/status/200'), 'guard' => localGuard()]);

    expect(UrlGuard::excerpt($res->data))->toBe('{"status":200}');
    expect(UrlGuard::excerpt(null))->toBe('');
    expect(UrlGuard::excerpt(['note' => "line one\nline two"], 14))->toBe('{"note":"line ');
});
