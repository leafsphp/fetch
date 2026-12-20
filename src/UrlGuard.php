<?php

namespace Leaf;

/**
 * Leaf URL Guard
 * ---------
 * Decides whether your server may fetch a url that somebody else supplied,
 * like a webhook or a callback. It refuses your app's own hosts, private and
 * local addresses, and the cloud metadata address.
 *
 * The rules and the shared test list live in the Shield repo (guard/SPEC.md).
 */
class UrlGuard
{
    public const OK = 'ok';
    public const BAD_URL = 'bad_url';
    public const BAD_SCHEME = 'bad_scheme';
    public const CREDENTIALS = 'credentials';
    public const BAD_PORT = 'bad_port';
    public const BAD_HOST = 'bad_host';
    public const OWN_HOST = 'own_host';
    public const UNRESOLVABLE = 'unresolvable';
    public const BLOCKED_ADDRESS = 'blocked_address';
    public const RESPONSE_TOO_LARGE = 'response_too_large';
    public const RESPONSE_TOO_SLOW = 'response_too_slow';

    /**
     * Addresses a guarded request may never reach
     */
    protected const BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8',
        '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
        '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4',
    ];

    protected const BLOCKED_V6 = [
        '::/96', 'fc00::/7', 'fe80::/10', 'ff00::/8', '2001:db8::/32', '2002::/16',
    ];

    /**
     * IPv6 ranges that carry an IPv4 address in their last four bytes
     */
    protected const EMBEDS_V4 = ['::ffff:0:0/96', '64:ff9b::/96'];

    protected static $config = [
        // ports a guarded request may use
        'ports' => [80, 443],

        // your app's own hosts. '*.example.com' covers every subdomain.
        // The host of the current request is always added for you.
        'ownHosts' => [],

        // hosts that may resolve to a private address, like a partner on your network
        'allow' => [],

        // write a line to the error log for every refused url
        'log' => true,

        // function called with the verdict every time a url is refused
        'onBlock' => null,

        // function that turns a host name into a list of addresses.
        // Leave empty to use DNS.
        'resolver' => null,

        // the most bytes a guarded request will read from an answer.
        // Reading stops there, so a huge answer cannot fill memory.
        'maxBytes' => 1048576,

        // the most seconds a guarded request may take from start to finish,
        // used when the request sets no timeout of its own
        'maxSeconds' => 30,
    ];

    /**
     * Update the guard's settings for every later check
     */
    public static function config(array $config): void
    {
        static::$config = array_merge(static::$config, $config);
    }

    /**
     * Check a url and return the verdict
     *
     * @return array{allowed: bool, reason: string, url: ?string, scheme: ?string, host: ?string, port: ?int, ip: ?string, pin: ?string}
     */
    public static function check(string $url, array $options = []): array
    {
        $config = array_merge(static::$config, $options);

        $verdict = static::judge($url, $config);

        if (!$verdict['allowed']) {
            static::report($verdict, $config);
        }

        return $verdict;
    }

    /**
     * Check a url and throw if it is refused
     *
     * @throws UrlBlockedException
     */
    public static function assert(string $url, array $options = []): array
    {
        $verdict = static::check($url, $options);

        if (!$verdict['allowed']) {
            throw new UrlBlockedException($verdict);
        }

        return $verdict;
    }

    /**
     * The size cap and deadline a guarded request runs under
     *
     * @return array{maxBytes: int, maxSeconds: int}
     */
    public static function limits(array $options = []): array
    {
        $config = array_merge(static::$config, $options);

        return [
            'maxBytes' => max(0, (int) $config['maxBytes']),
            'maxSeconds' => max(1, (int) $config['maxSeconds']),
        ];
    }

    /**
     * Record that the answer to an allowed request was cut off, and return
     * the verdict to throw. $reason is RESPONSE_TOO_LARGE or RESPONSE_TOO_SLOW.
     */
    public static function refuseAnswer(array $verdict, string $reason, array $options = []): array
    {
        $verdict['allowed'] = false;
        $verdict['reason'] = $reason;

        static::report($verdict, array_merge(static::$config, $options));

        return $verdict;
    }

    /**
     * A short, single-line, plain-text sample of an answer that is safe to
     * store and to print in a log. Use it instead of keeping the whole body
     * of an answer from a url somebody else supplied.
     *
     * Bytes that are not UTF-8 become one replacement character per run.
     * Line breaks, control characters and direction marks become spaces.
     * Nothing is escaped: escape the excerpt wherever you show it.
     *
     * @param mixed $body The answer's body. Text is used as it is, and a body
     * fetch already decoded from JSON is turned back into JSON first.
     */
    public static function excerpt($body, int $limit = 2048): string
    {
        if (!is_string($body) && $body !== null) {
            $body = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        if ($body === null || $body === '' || $limit <= 0) {
            return '';
        }

        // no character is longer than 4 bytes, so the rest is never needed
        $body = substr($body, 0, $limit * 4);

        $char = '[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]'
            . '|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
            . '|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';

        // walk the bytes from the start: a run of well-formed characters is
        // kept, and a run of anything else becomes one replacement character
        $text = preg_replace_callback(
            "/\\G(?:((?:$char)+)|(?:(?!$char)[\\x80-\\xFF])+)/",
            fn ($match) => ($match[1] ?? '') !== '' ? $match[1] : "\xEF\xBF\xBD",
            $body
        );

        $text = preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', ' ', (string) $text);

        preg_match_all('/./us', (string) $text, $characters);

        return implode('', array_slice($characters[0], 0, $limit));
    }

    /**
     * Is this address in a range a guarded request may never reach?
     */
    public static function isBlockedAddress(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return true;
        }

        if (strlen($packed) === 16) {
            foreach (static::EMBEDS_V4 as $range) {
                if (static::inRange($packed, $range)) {
                    $packed = substr($packed, 12);

                    break;
                }
            }
        }

        $ranges = strlen($packed) === 4 ? static::BLOCKED_V4 : static::BLOCKED_V6;

        foreach ($ranges as $range) {
            if (static::inRange($packed, $range)) {
                return true;
            }
        }

        return false;
    }

    protected static function judge(string $url, array $config): array
    {
        $verdict = [
            'allowed' => false,
            'reason' => static::BAD_URL,
            'url' => null,
            'scheme' => null,
            'host' => null,
            'port' => null,
            'ip' => null,
            'pin' => null,
        ];

        // spaces, control characters and backslashes are read differently by
        // different url parsers, so none of them get through
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return $verdict;
        }

        $parts = parse_url($url);

        if ($parts === false || empty($parts['scheme'])) {
            return $verdict;
        }

        $scheme = strtolower($parts['scheme']);
        $verdict['scheme'] = $scheme;

        if ($scheme !== 'http' && $scheme !== 'https') {
            $verdict['reason'] = static::BAD_SCHEME;

            return $verdict;
        }

        if (!isset($parts['host']) || $parts['host'] === '') {
            return $verdict;
        }

        $host = rtrim(strtolower(trim($parts['host'], '[]')), '.');
        $verdict['host'] = $host;

        if (isset($parts['user']) || isset($parts['pass'])) {
            $verdict['reason'] = static::CREDENTIALS;

            return $verdict;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $verdict['port'] = $port;

        if (!in_array($port, $config['ports'], true)) {
            $verdict['reason'] = static::BAD_PORT;

            return $verdict;
        }

        $isAddress = filter_var($host, FILTER_VALIDATE_IP) !== false;

        if (!$isAddress && !static::isPlainHostName($host)) {
            $verdict['reason'] = static::BAD_HOST;

            return $verdict;
        }

        $ownHosts = $config['ownHosts'];

        if (!empty($_SERVER['HTTP_HOST'])) {
            $ownHosts[] = preg_replace('/:\d+$/', '', strtolower($_SERVER['HTTP_HOST']));
        }

        if (static::matchesHost($host, $ownHosts)) {
            $verdict['reason'] = static::OWN_HOST;

            return $verdict;
        }

        $addresses = $isAddress ? [$host] : static::resolve($host, $config);

        if (empty($addresses)) {
            $verdict['reason'] = static::UNRESOLVABLE;

            return $verdict;
        }

        if (!static::matchesHost($host, $config['allow'])) {
            foreach ($addresses as $address) {
                if (static::isBlockedAddress($address)) {
                    $verdict['reason'] = static::BLOCKED_ADDRESS;
                    $verdict['ip'] = $address;

                    return $verdict;
                }
            }
        }

        $ip = $addresses[0];
        $isV6 = strpos($ip, ':') !== false;
        $urlHost = strpos($host, ':') !== false ? "[$host]" : $host;
        $defaultPort = $scheme === 'https' ? 443 : 80;

        // the url is rebuilt from its parts, so the fetcher reads exactly what was checked
        $rebuilt = "$scheme://$urlHost";
        $rebuilt .= $port === $defaultPort ? '' : ":$port";
        $rebuilt .= $parts['path'] ?? '/';
        $rebuilt .= isset($parts['query']) ? '?' . $parts['query'] : '';

        $verdict['allowed'] = true;
        $verdict['reason'] = static::OK;
        $verdict['url'] = $rebuilt;
        $verdict['ip'] = $ip;

        // a host name is pinned to the address that was checked
        $verdict['pin'] = $isAddress ? null : "$host:$port:" . ($isV6 ? "[$ip]" : $ip);

        return $verdict;
    }

    /**
     * A host name made of normal characters whose last label is not a number.
     * Hosts like 2130706433, 0x7f000001 and 127.1 are other ways to write an
     * address, and some libraries read them as 127.0.0.1.
     */
    protected static function isPlainHostName(string $host): bool
    {
        if (!preg_match('/^[a-z0-9._-]+$/', $host)) {
            return false;
        }

        $labels = explode('.', $host);
        $last = end($labels);

        return !preg_match('/^(0x[0-9a-f]*|[0-9]+)$/', $last);
    }

    protected static function matchesHost(string $host, array $list): bool
    {
        foreach ($list as $entry) {
            $entry = rtrim(strtolower($entry), '.');

            if ($entry === $host) {
                return true;
            }

            if (strpos($entry, '*.') === 0 && substr($host, -strlen($entry) + 1) === substr($entry, 1)) {
                return true;
            }
        }

        return false;
    }

    protected static function resolve(string $host, array $config): array
    {
        if (is_callable($config['resolver'])) {
            return array_values((array) call_user_func($config['resolver'], $host));
        }

        $addresses = [];

        set_error_handler(fn () => true);
        $records = dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        restore_error_handler();

        // IPv4 first, so the pinned address works on servers without IPv6
        foreach ($records as $record) {
            if (isset($record['ip'])) {
                $addresses[] = $record['ip'];
            }
        }

        foreach ($records as $record) {
            if (isset($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        if (empty($addresses)) {
            // names in the hosts file, like localhost, are not in DNS
            $addresses = gethostbynamel($host) ?: [];
        }

        return $addresses;
    }

    /**
     * Is a packed address inside a range written like 10.0.0.0/8?
     */
    protected static function inRange(string $packed, string $range): bool
    {
        [$network, $bits] = explode('/', $range);
        $network = inet_pton($network);
        $bits = (int) $bits;

        if (strlen($network) !== strlen($packed)) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;

        if (strncmp($packed, $network, $bytes) !== 0) {
            return false;
        }

        if ($rest === 0) {
            return true;
        }

        $mask = 0xff << (8 - $rest) & 0xff;

        return (ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    protected static function report(array $verdict, array $config): void
    {
        if ($config['log']) {
            // the path and query are left out, because they can hold tokens
            error_log(sprintf(
                in_array($verdict['reason'], [static::RESPONSE_TOO_LARGE, static::RESPONSE_TOO_SLOW], true)
                    ? 'Leaf UrlGuard stopped reading an answer: host=%s port=%s reason=%s'
                    : 'Leaf UrlGuard refused an outbound request: host=%s port=%s reason=%s',
                $verdict['host'] ?? 'unknown',
                $verdict['port'] ?? 'unknown',
                $verdict['reason']
            ));
        }

        if (is_callable($config['onBlock'])) {
            call_user_func($config['onBlock'], $verdict);
        }
    }
}
