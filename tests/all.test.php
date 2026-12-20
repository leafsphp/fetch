<?php

use Leaf\Fetch;
use Leaf\UrlBlockedException;

test('all() returns every response under the key it was given', function () {
    $responses = fetch()->all([
        'users' => serverUrl('/echo?list=users'),
        'orders' => serverUrl('/echo?list=orders'),
    ]);

    expect(array_keys($responses))->toBe(['users', 'orders']);
    expect($responses['users']->status)->toBe(200);
    expect($responses['users']->data->query->list)->toBe('users');
    expect($responses['orders']->data->query->list)->toBe('orders');
});

test('all() keeps the order of a plain list', function () {
    $responses = Fetch::all([
        serverUrl('/slow?s=1'),
        serverUrl('/echo'),
    ]);

    expect(array_keys($responses))->toBe([0, 1]);
    expect($responses[0]->data->slept)->toBeTrue();
    expect($responses[1]->data->path)->toBe('/echo');
});

test('all() takes urls and full requests together', function () {
    $responses = Fetch::all([
        'read' => serverUrl('/echo'),
        'write' => [
            'url' => serverUrl('/echo'),
            'method' => 'POST',
            'data' => ['title' => 'Ship fetch'],
        ],
    ]);

    expect($responses['read']->data->method)->toBe('GET');
    expect($responses['write']->data->method)->toBe('POST');
    expect($responses['write']->data->json->title)->toBe('Ship fetch');
});

test('all() applies shared config to every request and lets a request override it', function () {
    $responses = Fetch::all([
        'shared' => serverUrl('/echo'),
        'own' => ['url' => serverUrl('/echo'), 'headers' => ['X-Team' => 'orders']],
    ], ['headers' => ['X-Team' => 'users']]);

    expect($responses['shared']->data->headers->{'x-team'})->toBe('users');
    expect($responses['own']->data->headers->{'x-team'})->toBe('orders');
});

test('all() uses baseUrl like any other request', function () {
    Fetch::baseUrl(serverUrl());

    $responses = Fetch::all(['/echo', '/text']);

    expect($responses[0]->data->path)->toBe('/echo');
    expect($responses[1]->data)->toBe('plain text body');
});

test('all() runs its requests at the same time', function () {
    // one server each, so the answers can only arrive together if the
    // requests really were sent together
    $urls = [
        serverUrl('/slow?s=1'),
        spareServerUrl(1, '/slow?s=1'),
        spareServerUrl(2, '/slow?s=1'),
    ];

    $startedAt = microtime(true);

    $responses = Fetch::all($urls);

    $seconds = microtime(true) - $startedAt;

    expect($responses)->toHaveCount(3);
    expect($seconds)->toBeLessThan(2.5);
});

test('concurrency caps how many requests run at once', function () {
    $startedAt = microtime(true);

    Fetch::all([
        serverUrl('/slow?s=1'),
        serverUrl('/slow?s=1'),
    ], ['concurrency' => 1]);

    expect(microtime(true) - $startedAt)->toBeGreaterThan(1.9);
});

test('no more than ten requests run at once unless you say so', function () {
    $options = new ReflectionProperty(Fetch::class, 'options');

    expect($options->getValue()['concurrency'])->toBe(10);
});

test('the concurrency default can be changed with config', function () {
    Fetch::config(['concurrency' => 1]);

    $startedAt = microtime(true);

    try {
        Fetch::all([serverUrl('/slow?s=1'), serverUrl('/slow?s=1')]);
    } finally {
        Fetch::config(['concurrency' => 10]);
    }

    expect(microtime(true) - $startedAt)->toBeGreaterThan(1.9);
});

test('concurrency 0 removes the cap', function () {
    $responses = Fetch::all(array_fill(0, 12, serverUrl('/echo')), ['concurrency' => 0]);

    expect($responses)->toHaveCount(12);
});

test('all() throws when one of the requests fails', function () {
    Fetch::all([
        'up' => serverUrl('/echo'),
        'down' => ['url' => 'http://127.0.0.1:59999/nope', 'timeout' => 2],
    ]);
})->throws(Exception::class, '127.0.0.1:59999/nope');

test('non-2xx statuses in all() are returned, not thrown', function () {
    $responses = Fetch::all([serverUrl('/status/404'), serverUrl('/status/500')]);

    expect($responses[0]->status)->toBe(404);
    expect($responses[1]->status)->toBe(500);
});

test('all() respects a per-request timeout', function () {
    Fetch::all([
        serverUrl('/echo'),
        ['url' => serverUrl('/slow?s=5'), 'timeout' => 1],
    ]);
})->throws(Exception::class);

test('all() with nothing to do returns an empty list', function () {
    expect(Fetch::all([]))->toBe([]);
});

test('all() refuses an entry that is not a url or a request', function () {
    Fetch::all(['bad' => 42]);
})->throws(InvalidArgumentException::class, 'bad');

test('guarded requests in all() are still checked', function () {
    Fetch::all([
        serverUrl('/echo'),
        ['url' => serverUrl('/echo'), 'guard' => ['log' => false]],
    ]);
})->throws(UrlBlockedException::class);

test('a guarded request in all() follows a redirect that passes the check', function () {
    $responses = Fetch::all([
        'plain' => serverUrl('/echo'),
        'guarded' => ['url' => serverUrl('/redirect'), 'guard' => localGuard()],
    ]);

    expect($responses['guarded']->status)->toBe(200);
    expect($responses['guarded']->data->path)->toBe('/echo');
});

test('a guarded request in all() refuses a redirect to the cloud metadata address', function () {
    Fetch::all([
        'plain' => serverUrl('/echo'),
        'guarded' => [
            'url' => serverUrl('/redirect-to'),
            'params' => ['to' => 'http://169.254.169.254/latest/meta-data/'],
            'guard' => localGuard(),
        ],
    ]);
})->throws(UrlBlockedException::class);
