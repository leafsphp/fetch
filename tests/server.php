<?php

// Tiny echo server used by the test suite. Run with:
// php -S 127.0.0.1:<port> tests/server.php

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

$headers = [];
foreach ($_SERVER as $key => $value) {
    if (strpos($key, 'HTTP_') === 0) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) {
    $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
}

if ($path === '/text') {
    header('Content-Type: text/plain');
    echo 'plain text body';

    return;
}

if (preg_match('#^/status/(\d+)$#', $path, $m)) {
    http_response_code((int) $m[1]);
    header('Content-Type: application/json');
    echo json_encode(['status' => (int) $m[1]]);

    return;
}

if ($path === '/slow') {
    sleep((int) ($_GET['s'] ?? 2));
    header('Content-Type: application/json');
    echo json_encode(['slept' => true]);

    return;
}

if ($path === '/answer') {
    // an answer shaped by the caller, for the guard's size and time limits
    $bytes = (int) ($_GET['bytes'] ?? 0);
    $body = str_repeat(!empty($_GET['gzip']) ? "\0" : 'a', $bytes);

    while (ob_get_level()) {
        ob_end_flush();
    }

    if (!empty($_GET['wait'])) {
        usleep((int) ((float) $_GET['wait'] * 1000000));
    }

    header('Content-Type: text/plain');

    if (!empty($_GET['gzip'])) {
        $body = gzencode($body);
        header('Content-Encoding: gzip');
    }

    if (!empty($_GET['declare'])) {
        header('Content-Length: ' . strlen($body));
    }

    if (!empty($_GET['between'])) {
        foreach (str_split($body) as $byte) {
            echo $byte;
            flush();
            usleep((int) ((float) $_GET['between'] * 1000000));
        }

        return;
    }

    foreach (str_split($body, 8192) as $piece) {
        echo $piece;
        flush();
    }

    return;
}

if ($path === '/set-cookie') {
    header('Set-Cookie: planted=yes; Path=/');
    header('Content-Type: application/json');
    echo json_encode(['cookie' => $_SERVER['HTTP_COOKIE'] ?? null]);

    return;
}

if ($path === '/basic-auth') {
    header('Content-Type: application/json');
    echo json_encode([
        'user' => $_SERVER['PHP_AUTH_USER'] ?? null,
        'pass' => $_SERVER['PHP_AUTH_PW'] ?? null,
    ]);

    return;
}

if ($path === '/redirect-to') {
    http_response_code((int) ($_GET['status'] ?? 302));
    header('Location: ' . ($_GET['to'] ?? '/echo'));

    return;
}

if ($path === '/redirect') {
    http_response_code(302);
    header('Location: /echo');

    return;
}

// default: echo everything back
$rawBody = file_get_contents('php://input');

header('Content-Type: application/json');
header('X-Echo-Server: fetch-tests');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $path,
    'uri' => $_SERVER['REQUEST_URI'],
    'query' => $_GET,
    'headers' => $headers,
    'body' => $rawBody,
    'json' => json_decode($rawBody, true),
]);
