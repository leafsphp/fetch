<?php

namespace Leaf;

/**
 * Leaf Fetch
 * ---------
 * Plain simple PHP http client.
 */
class Fetch
{
    public const HEAD = 'HEAD';
    public const GET = 'GET';
    public const POST = 'POST';
    public const PUT = 'PUT';
    public const PATCH = 'PATCH';
    public const DELETE = 'DELETE';
    public const OPTIONS = 'OPTIONS';
    public const OVERRIDE = '_METHOD';

    private static $handler = null;

    /**
     * Default fetch options. Every option listed here is honoured —
     * pass any of them per-request or set them app-wide with Fetch::config().
     */
    protected static $options = [
        // `url` is the server URL that will be used for the request
        'url' => null,

        // `method` is the request method to be used when making the request
        'method' => 'GET',

        // `baseUrl` is prepended to `url` unless `url` is absolute (starts with http:// or https://)
        'baseUrl' => '',

        // `headers` are custom headers to be sent with the request
        'headers' => [],

        // `params` are URL query parameters appended to the URL for ANY method.
        // On GET requests, `data` behaves the same way.
        'params' => [],

        // `data` is the data sent as the request body. Arrays are JSON encoded
        // and sent as application/json by default; set a Content-Type of
        // application/x-www-form-urlencoded to send classic form encoding
        // instead. A string is sent as it is, so set its Content-Type yourself.
        // On GET requests, `data` is appended to the URL as query parameters.
        'data' => [],

        // `timeout` specifies the number of SECONDS before the request times out.
        // Default is 0 (no timeout).
        'timeout' => 0,

        // `auth` enables HTTP Basic auth: ['username' => ..., 'password' => ...]
        // For Bearer tokens, use an Authorization header instead.
        'auth' => [],

        // `maxRedirects` defines the maximum number of redirects to follow.
        // If set to 0, no redirects will be followed.
        'maxRedirects' => 5,

        // If true, fetch will NOT try to parse the response body as JSON
        'rawResponse' => false,

        // CURLOPT_SSL_VERIFYHOST accepts only 0 (false) or 2 (true)
        'verifyHost' => true,

        // CURLOPT_SSL_VERIFYPEER
        'verifyPeer' => true,

        // Additional raw curl options. These are applied last, so they can
        // override anything fetch sets up.
        'curl' => [],

        // `guard` checks the url before calling it. Turn it on whenever the url
        // comes from somebody else, like a webhook or a callback. A guarded
        // request refuses your app's own hosts, private and local addresses and
        // the cloud metadata address, and checks every redirect the same way.
        // The answer is guarded too: reading stops at 1 MiB, the whole request
        // has 30 seconds unless you set `timeout`, a compressed answer is not
        // expanded and cookies are not kept.
        // Pass true, or an array of UrlGuard options like ['ownHosts' => [...]]
        // or ['maxBytes' => 65536, 'maxSeconds' => 10].
        'guard' => false,

        // `concurrency` is how many requests Fetch::all() runs at the same time.
        // The rest of the list waits its turn. 0 removes the cap.
        'concurrency' => 10,
    ];

    /**
     * Set a base url which is prepended to relative request urls
     * @param string $url
     */
    public static function baseUrl($url)
    {
        static::$options['baseUrl'] = $url;
    }

    /**
     * Update default options for all subsequent requests
     * @param array $options
     */
    public static function config(array $options)
    {
        static::$options = array_merge(static::$options, $options);
    }

    /**
     * Base method for network requests
     * @throws \Exception
     */
    public static function request($options)
    {
        $options = array_merge(static::$options, $options);

        return static::call($options);
    }

    /**
     * Make a get request
     * @throws \Exception
     */
    public static function get($url, $config = [])
    {
        return static::request(array_merge($config, ['url' => $url]));
    }

    /**
     * Make a post request
     * @throws \Exception
     */
    public static function post($url, $data = [], $config = [])
    {
        return static::request(array_merge($config, ['url' => $url, 'data' => $data, 'method' => static::POST]));
    }

    /**
     * Make a put request
     * @throws \Exception
     */
    public static function put($url, $data = [], $config = [])
    {
        return static::request(array_merge($config, ['url' => $url, 'data' => $data, 'method' => static::PUT]));
    }

    /**
     * Make a patch request
     * @throws \Exception
     */
    public static function patch($url, $data = [], $config = [])
    {
        return static::request(array_merge($config, ['url' => $url, 'data' => $data, 'method' => static::PATCH]));
    }

    /**
     * Make a delete request
     * @throws \Exception
     */
    public static function delete($url, $config = [])
    {
        return static::request(array_merge($config, ['url' => $url, 'method' => static::DELETE]));
    }

    /**
     * Make a head request
     * @throws \Exception
     */
    public static function head($url, $config = [])
    {
        return static::request(array_merge($config, ['url' => $url, 'method' => static::HEAD]));
    }

    /**
     * Make an options request
     * @throws \Exception
     */
    public static function options($url, $config = [])
    {
        return static::request(array_merge($config, ['url' => $url, 'method' => static::OPTIONS]));
    }

    /**
     * Make several requests at the same time and wait for all of them.
     *
     * Each entry is a url or a request array, and the responses come back
     * under the same keys. `$config` is applied to every request, and its
     * `concurrency` key sets how many run at once (10 by default, 0 for no cap).
     *
     * @param array $requests
     * @param array $config
     * @return array
     * @throws \Exception If any of the requests fails
     */
    public static function all(array $requests, array $config = [])
    {
        $limit = (int) ($config['concurrency'] ?? static::$options['concurrency']);

        $states = [];

        foreach ($requests as $key => $request) {
            if (is_string($request)) {
                $request = ['url' => $request];
            }

            if (!is_array($request)) {
                throw new \InvalidArgumentException("Fetch: request [$key] must be a url or an array of options");
            }

            $states[$key] = static::prepare(array_merge(static::$options, $config, $request));
        }

        if (empty($states)) {
            return [];
        }

        $multi = curl_multi_init();

        if ($limit > 0) {
            curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, $limit);
        }

        $pending = [];
        $responses = [];
        $failures = [];

        foreach ($states as $key => &$state) {
            try {
                $handle = static::hop($state);
                $pending[spl_object_id($handle)] = $key;

                curl_multi_add_handle($multi, $handle);
            } catch (\Throwable $error) {
                $failures[$key] = $error;
            }
        }

        unset($state);

        while (!empty($pending)) {
            curl_multi_exec($multi, $running);

            while ($done = curl_multi_info_read($multi)) {
                $handle = $done['handle'];
                $key = $pending[spl_object_id($handle)];
                $error = '';

                if ($done['result'] !== CURLE_OK) {
                    $error = curl_error($handle) ?: curl_strerror($done['result']);
                }

                $states[$key]['errno'] = $done['result'];

                $response = (string) curl_multi_getcontent($handle);
                $info = curl_getinfo($handle);

                unset($pending[spl_object_id($handle)]);
                curl_multi_remove_handle($multi, $handle);

                try {
                    if (static::settle($states[$key], $error, $info)) {
                        $responses[$key] = static::respond($states[$key]['request'], $response, $info);

                        continue;
                    }

                    // a guarded request was redirected: check the next address and go again
                    $handle = static::hop($states[$key]);
                    $pending[spl_object_id($handle)] = $key;

                    curl_multi_add_handle($multi, $handle);
                } catch (\Throwable $error) {
                    $failures[$key] = $error;
                }
            }

            if (!empty($pending) && $running && curl_multi_select($multi, 1.0) === -1) {
                usleep(1000);
            }
        }

        curl_multi_close($multi);

        if (!empty($failures)) {
            throw reset($failures);
        }

        $ordered = [];

        foreach ($states as $key => $unused) {
            $ordered[$key] = $responses[$key];
        }

        return $ordered;
    }

    /**
     * @throws \Exception
     */
    private static function call($request)
    {
        $state = static::prepare($request);

        while (true) {
            $handle = static::hop($state);
            $response = curl_exec($handle);
            $state['errno'] = curl_errno($handle);

            if (static::settle($state, curl_error($handle), curl_getinfo($handle))) {
                break;
            }
        }

        return static::respond($request, (string) $response, curl_getinfo($handle));
    }

    /**
     * Turn a request into the curl options and redirect state needed to send it
     */
    private static function prepare(array $request): array
    {
        $curlOptions = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => $request['maxRedirects'],
            CURLOPT_HEADER => true,
            CURLOPT_SSL_VERIFYPEER => $request['verifyPeer'],
            CURLOPT_SSL_VERIFYHOST => $request['verifyHost'] === false ? 0 : 2,
            // If an empty string, '', is set, a header containing all supported encoding types is sent
            CURLOPT_ENCODING => '',
        ];

        if (!empty($request['headers'])) {
            $formattedHeaders = [];

            foreach ($request['headers'] as $key => $value) {
                $formattedHeaders[] = $key . ': ' . $value;
            }

            $curlOptions[CURLOPT_HTTPHEADER] = $formattedHeaders;
        }

        $queryParams = $request['params'] ?? [];

        if ($request['method'] !== static::GET) {
            if ($request['method'] === static::POST) {
                $curlOptions[CURLOPT_POST] = true;
            } else {
                if ($request['method'] === static::HEAD) {
                    $curlOptions[CURLOPT_NOBODY] = true;
                }

                $curlOptions[CURLOPT_CUSTOMREQUEST] = $request['method'];
            }

            $data = $request['data'];

            if ($data === null || $data === '' || $data === []) {
                // nothing to send. POST still needs an empty body, or curl waits for one
                if ($request['method'] === static::POST) {
                    $curlOptions[CURLOPT_POSTFIELDS] = '';
                }
            } elseif (is_string($data)) {
                // a string is a body the caller already encoded, so it goes out untouched
                $curlOptions[CURLOPT_POSTFIELDS] = $data;
            } elseif (static::hasHeader($request['headers'], 'Content-Type', 'application/x-www-form-urlencoded')) {
                $curlOptions[CURLOPT_POSTFIELDS] = http_build_query($data);
            } else {
                $curlOptions[CURLOPT_POSTFIELDS] = json_encode($data);

                // without this curl labels the JSON body as a form
                if (!static::hasHeader($request['headers'], 'Content-Type')) {
                    $curlOptions[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
                }
            }
        } elseif (is_array($request['data']) && !empty($request['data'])) {
            $queryParams = array_merge($request['data'], $queryParams);
        }

        $url = $request['url'] ?? '';

        if (!empty($queryParams)) {
            $url .= (strpos($url, '?') !== false) ? '&' : '?';
            $url .= static::buildQueryString($queryParams);
        }

        // baseUrl only applies to relative urls
        if (!preg_match('/^https?:\/\//i', $url)) {
            $url = $request['baseUrl'] . $url;
        }

        $curlOptions[CURLOPT_URL] = $url;

        if (!empty($request['auth'])) {
            $curlOptions[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            $curlOptions[CURLOPT_USERPWD] = ($request['auth']['username'] ?? '') . ':' . ($request['auth']['password'] ?? '');
        }

        if (($request['timeout'] ?? 0) > 0) {
            $curlOptions[CURLOPT_TIMEOUT] = $request['timeout'];
        }

        // user-supplied curl options are applied last so they win
        foreach ($request['curl'] as $key => $value) {
            $curlOptions[$key] = $value;
        }

        $guard = $request['guard'] ?? false;

        return [
            'request' => $request,
            'curl' => $curlOptions,
            'url' => $url,
            'guard' => $guard,
            'guardOptions' => is_array($guard) ? $guard : [],
            'redirectsLeft' => (int) $request['maxRedirects'],
            'firstHost' => null,
            'verdict' => null,
            'limits' => null,
            'errno' => 0,
        ];
    }

    /**
     * Build the curl handle for the address a request is about to call
     *
     * @throws UrlBlockedException
     */
    private static function hop(array &$state): \CurlHandle
    {
        if ($state['guard']) {
            // curl never picks the destination of a guarded request: every hop is
            // checked, pinned to the address that was checked, and kept to http(s).
            // These are set after the user's curl options so they cannot be undone.
            $verdict = UrlGuard::assert($state['url'], $state['guardOptions']);
            $state['url'] = $verdict['url'];
            $state['firstHost'] ??= $verdict['host'];

            if ($verdict['host'] !== $state['firstHost']) {
                // credentials stay with the host they were meant for
                unset($state['curl'][CURLOPT_USERPWD], $state['curl'][CURLOPT_HTTPAUTH]);

                $state['curl'][CURLOPT_HTTPHEADER] = array_values(array_filter(
                    $state['curl'][CURLOPT_HTTPHEADER] ?? [],
                    fn ($line) => !preg_match('/^(authorization|cookie|proxy-authorization)\s*:/i', $line)
                ));
            }

            $state['curl'][CURLOPT_URL] = $state['url'];
            $state['curl'][CURLOPT_FOLLOWLOCATION] = false;
            $state['curl'][CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            $state['curl'][CURLOPT_RESOLVE] = $verdict['pin'] === null ? [] : [$verdict['pin']];

            // The answer comes from somebody else's server, so it is read under
            // limits: a size cap, a deadline, no expanding and no cookies.
            $limits = UrlGuard::limits($state['guardOptions']);
            $state['verdict'] = $verdict;
            $state['limits'] = $limits;

            // a compressed answer is handed back as it arrived, or a few bytes
            // on the wire could expand past the cap
            unset(
                $state['curl'][CURLOPT_ENCODING],
                $state['curl'][CURLOPT_COOKIEJAR],
                $state['curl'][CURLOPT_COOKIEFILE],
                $state['curl'][CURLOPT_COOKIELIST]
            );

            // refuses a declared length over the cap before the body is read,
            // and stops an undeclared one as soon as it passes the cap
            $state['curl'][CURLOPT_NOPROGRESS] = false;
            $state['curl'][CURLOPT_XFERINFOFUNCTION] = fn ($handle, $declared, $received) => max($declared, $received) > $limits['maxBytes'] ? 1 : 0;
            unset($state['curl'][CURLOPT_PROGRESSFUNCTION]);

            if (empty($state['curl'][CURLOPT_TIMEOUT]) && empty($state['curl'][CURLOPT_TIMEOUT_MS])) {
                // one deadline for the whole exchange, so a slow drip cannot hold a worker
                $state['curl'][CURLOPT_TIMEOUT] = $limits['maxSeconds'];
            }
        }

        static::$handler = curl_init();

        curl_setopt_array(static::$handler, $state['curl']);

        return static::$handler;
    }

    /**
     * Deal with a finished hop. Returns true when the request is over, and
     * false when a guarded request was redirected and has another hop to make.
     *
     * @throws \Exception
     */
    private static function settle(array &$state, string $error, array $info): bool
    {
        $request = $state['request'];
        $url = $state['url'];

        if (function_exists('crash')) {
            // outbound calls are prime crash-journey material: url + status
            // + duration only, never request or response bodies
            crash()->leaveCrumb("{$request['method']} $url", 'http', [
                'status' => $info['http_code'] ?? 0,
                'ms' => round(($info['total_time'] ?? 0) * 1000),
            ], false);
        }

        if ($state['guard'] && $state['verdict'] !== null) {
            $tooLarge = $state['errno'] === CURLE_ABORTED_BY_CALLBACK
                || (!$error && ($info['size_download'] ?? 0) > $state['limits']['maxBytes']);

            if ($tooLarge) {
                throw new ResponseBlockedException(UrlGuard::refuseAnswer($state['verdict'], UrlGuard::RESPONSE_TOO_LARGE, $state['guardOptions']));
            }

            if ($state['errno'] === CURLE_OPERATION_TIMEDOUT) {
                throw new ResponseBlockedException(UrlGuard::refuseAnswer($state['verdict'], UrlGuard::RESPONSE_TOO_SLOW, $state['guardOptions']));
            }
        }

        if ($error) {
            throw new \Exception("Fetch: $error [$url]");
        }

        $status = $info['http_code'] ?? 0;
        $next = $info['redirect_url'] ?? '';

        if (!$state['guard'] || $next === '' || !in_array($status, [301, 302, 303, 307, 308], true)) {
            return true;
        }

        if ((int) $request['maxRedirects'] <= 0) {
            // maxRedirects 0 means "do not follow": hand back the redirect itself
            return true;
        }

        if ($state['redirectsLeft'] <= 0) {
            throw new \Exception("Fetch: Maximum ({$request['maxRedirects']}) redirects followed [$url]");
        }

        $state['redirectsLeft']--;
        $state['url'] = $next;

        // like a browser, a 303 (or a 301/302 after a POST) is followed with a plain GET
        if ($status === 303 || ($status !== 307 && $status !== 308 && $request['method'] === static::POST)) {
            unset(
                $state['curl'][CURLOPT_POST],
                $state['curl'][CURLOPT_POSTFIELDS],
                $state['curl'][CURLOPT_CUSTOMREQUEST],
                $state['curl'][CURLOPT_NOBODY]
            );

            $state['curl'][CURLOPT_HTTPGET] = true;
        }

        return false;
    }

    /**
     * Build the response object from what curl returned
     */
    private static function respond(array $request, string $response, array $info): object
    {
        // Split the full response in its headers and body
        $headerSize = $info['header_size'];
        $header = substr($response, 0, $headerSize);
        $body = substr($response, $headerSize);
        $httpCode = $info['http_code'];

        if (!$request['rawResponse']) {
            if (trim($body) === '') {
                $body = null;
            } else {
                $decoded = json_decode($body);

                // keep the raw body if it isn't valid JSON
                if ($decoded !== null || strtolower(trim($body)) === 'null') {
                    $body = $decoded;
                }
            }
        }

        return (object) [
            // `data` is the response that was provided by the server
            'data' => $body,

            // `status` is the HTTP status code from the server response
            'status' => $httpCode,

            // `headers` the HTTP headers that the server responded with.
            // All header names are lower cased and can be accessed using the bracket notation.
            // Example: `response.headers['content-type']`
            'headers' => static::parseHeaders($header),

            // `request` is the request that generated this response
            'request' => $request,
        ];
    }

    /**
     * Case-insensitively check whether a header is set, or set to a given value
     */
    private static function hasHeader(array $headers, string $name, ?string $value = null): bool
    {
        foreach ($headers as $key => $headerValue) {
            if (strcasecmp($key, $name) === 0) {
                return $value === null || stripos((string) $headerValue, $value) !== false;
            }
        }

        return false;
    }

    /**
     * Build a query string, keeping array brackets readable: ?page=2&tags[0]=php
     */
    private static function buildQueryString(array $params): string
    {
        return str_ireplace(['%5B', '%5D'], ['[', ']'], http_build_query(self::buildHTTPCurlQuery($params)));
    }

    /**
     * Parse raw response headers into an array with lower cased header names
     * @param string $raw_headers raw headers
     * @return array
     */
    private static function parseHeaders(string $raw_headers): array
    {
        $key = '';
        $headers = [];

        foreach (explode("\n", $raw_headers) as $i => $h) {
            $h = explode(':', $h, 2);

            if (isset($h[1])) {
                $headerName = strtolower($h[0]);

                if (!isset($headers[$headerName])) {
                    $headers[$headerName] = trim($h[1]);
                } elseif (is_array($headers[$headerName])) {
                    $headers[$headerName] = array_merge($headers[$headerName], [trim($h[1])]);
                } else {
                    $headers[$headerName] = array_merge([$headers[$headerName]], [trim($h[1])]);
                }

                $key = $headerName;
            } else {
                if (substr($h[0], 0, 1) == "\t") {
                    $headers[$key] .= "\r\n\t" . trim($h[0]);
                } elseif (!$key) {
                    $headers[0] = trim($h[0]);
                }
            }
        }

        return $headers;
    }

    public static function getInfo($opt = false)
    {
        if (!$opt) {
            return curl_getinfo(static::$handler);
        }

        return curl_getinfo(static::$handler, $opt);
    }

    /**
     * This function is useful for serializing multidimensional arrays, and avoid getting
     * the 'Array to string conversion' notice
     * @param array $data array to flatten.
     * @param bool|string $parent parent key or false if no parent
     * @return array
     *
     * @author Mashape (https://www.mashape.com)
     */
    public static function buildHTTPCurlQuery(array $data, $parent = false): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if ($parent) {
                $new_key = sprintf('%s[%s]', $parent, $key);
            } else {
                $new_key = $key;
            }

            if (!$value instanceof \CURLFile and (is_array($value) or is_object($value))) {
                $result = array_merge($result, self::buildHTTPCurlQuery($value, $new_key));
            } else {
                $result[$new_key] = $value;
            }
        }

        return $result;
    }
}
