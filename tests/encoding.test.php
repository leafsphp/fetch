<?php

use Leaf\Fetch;

test('arrays post as JSON by default', function () {
    $res = Fetch::post(serverUrl('/echo'), ['sku' => 'leaf-tee', 'qty' => 2]);

    expect($res->data->body)->toBe('{"sku":"leaf-tee","qty":2}');
    expect($res->data->json->sku)->toBe('leaf-tee');
});

test('a form-urlencoded content type switches to classic form encoding', function () {
    $res = fetch([
        'method' => 'POST',
        'url' => serverUrl('/echo'),
        'data' => ['sku' => 'leaf-tee'],
        'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
    ]);

    expect($res->data->body)->toBe('sku=leaf-tee');
});

test('the content type check is case-insensitive', function () {
    $res = fetch([
        'method' => 'POST',
        'url' => serverUrl('/echo'),
        'data' => ['sku' => 'leaf-tee'],
        'headers' => ['content-type' => 'application/x-www-form-urlencoded; charset=utf-8'],
    ]);

    expect($res->data->body)->toBe('sku=leaf-tee');
});

test('on GET, data becomes query parameters', function () {
    $res = fetch(['url' => serverUrl('/echo'), 'data' => ['page' => 2, 'tags' => ['php']]]);

    expect($res->data->query->page)->toBe('2');
    expect($res->data->query->tags)->toEqual(['php']);
    expect($res->data->uri)->toContain('tags[0]=php');
});

test('query values with special characters survive encoding', function () {
    $res = fetch(['url' => serverUrl('/echo'), 'data' => ['q' => 'a&b=c d']]);

    expect($res->data->query->q)->toBe('a&b=c d');
});

test('GET data merges into an existing query string', function () {
    $res = fetch(['url' => serverUrl('/echo?keep=1'), 'data' => ['page' => 2]]);

    expect($res->data->query->keep)->toBe('1');
    expect($res->data->query->page)->toBe('2');
});

test('params are appended to the url for any method', function () {
    $get = fetch(['url' => serverUrl('/echo'), 'params' => ['page' => 3]]);
    $post = fetch([
        'method' => 'POST',
        'url' => serverUrl('/echo'),
        'params' => ['notify' => 'yes'],
        'data' => ['sku' => 'leaf-tee'],
    ]);

    expect($get->data->query->page)->toBe('3');
    expect($post->data->query->notify)->toBe('yes');
    expect($post->data->json->sku)->toBe('leaf-tee');
});

test('a JSON body is sent as application/json', function () {
    $res = Fetch::post(serverUrl('/echo'), ['a' => 1]);

    expect($res->data->headers->{'content-type'})->toBe('application/json');
    expect($res->data->body)->toBe('{"a":1}');
});

test('PUT, PATCH and DELETE label a JSON body too', function (string $method) {
    $res = fetch(['method' => $method, 'url' => serverUrl('/echo'), 'data' => ['a' => 1]]);

    expect($res->data->method)->toBe($method);
    expect($res->data->headers->{'content-type'})->toBe('application/json');
    expect($res->data->body)->toBe('{"a":1}');
})->with(['PUT', 'PATCH', 'DELETE']);

test('a content type set by the caller is kept', function (string $name) {
    $res = fetch([
        'method' => 'POST',
        'url' => serverUrl('/echo'),
        'data' => ['a' => 1],
        'headers' => [$name => 'application/vnd.api+json'],
    ]);

    expect($res->data->headers->{'content-type'})->toBe('application/vnd.api+json');
    expect($res->data->body)->toBe('{"a":1}');
})->with(['Content-Type', 'content-type', 'CONTENT-TYPE']);

test('the JSON content type is added next to other headers', function () {
    $res = fetch([
        'method' => 'POST',
        'url' => serverUrl('/echo'),
        'data' => ['a' => 1],
        'headers' => ['X-Request-Id' => 'abc'],
    ]);

    expect($res->data->headers->{'content-type'})->toBe('application/json');
    expect($res->data->headers->{'x-request-id'})->toBe('abc');
});

test('form encoding keeps its own content type', function () {
    $res = fetch([
        'method' => 'POST',
        'url' => serverUrl('/echo'),
        'data' => ['sku' => 'leaf-tee'],
        'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
    ]);

    expect($res->data->headers->{'content-type'})->toBe('application/x-www-form-urlencoded');
});

test('a string body is sent as it is', function () {
    $res = fetch([
        'method' => 'POST',
        'url' => serverUrl('/echo'),
        'data' => '<order sku="leaf-tee"/>',
        'headers' => ['Content-Type' => 'application/xml'],
    ]);

    expect($res->data->body)->toBe('<order sku="leaf-tee"/>');
    expect($res->data->headers->{'content-type'})->toBe('application/xml');
});

test('a string body is never labelled as JSON for the caller', function () {
    $res = fetch(['method' => 'POST', 'url' => serverUrl('/echo'), 'data' => '{"a":1}']);

    expect($res->data->body)->toBe('{"a":1}');
    expect($res->data->headers->{'content-type'})->not->toBe('application/json');
});

test('a request with no data sends no body', function (string $method) {
    $res = fetch(['method' => $method, 'url' => serverUrl('/echo')]);

    expect($res->data->method)->toBe($method);
    expect($res->data->body)->toBe('');
    expect($res->data->headers->{'content-type'} ?? null)->not->toBe('application/json');
})->with(['POST', 'PUT', 'PATCH', 'DELETE']);

test('all() labels JSON bodies as well', function () {
    $res = Fetch::all([
        'order' => ['method' => 'POST', 'url' => serverUrl('/echo'), 'data' => ['a' => 1]],
    ]);

    expect($res['order']->data->headers->{'content-type'})->toBe('application/json');
});
