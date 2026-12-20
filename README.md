<!-- markdownlint-disable no-inline-html -->
<p align="center">
  <br><br>
  <img src="https://leafphp.dev/logo-circle.png" height="100"/>
  <h1 align="center">Fetch</h1>
  <br><br>
</p>

[![Latest Stable Version](https://poser.pugx.org/leafs/fetch/v/stable)](https://packagist.org/packages/leafs/leaf)
[![Total Downloads](https://poser.pugx.org/leafs/fetch/downloads)](https://packagist.org/packages/leafs/leaf)
[![License](https://poser.pugx.org/leafs/fetch/license)](https://packagist.org/packages/leafs/leaf)

When building your applications, you will probably end up needing to call APIs or fetch data from external sources. Leaf provides a simple and easy way to do this using Fetch. Fetch provides a clean and modern interface for making network requests in PHP. It is inspired by JavaScript's Fetch API, Axios and uses elements from Unirest PHP.

## fetch example

```php
$res = fetch('https://jsonplaceholder.typicode.com/todos/');

// data returned is saved in the $data property just like axios
response()->json($res->data);
```

You can also use the entire fetch object to make requests:

```php
$res = fetch()->post('https://jsonplaceholder.typicode.com/posts', [
  'title' => 'foo',
  'body' => 'bar',
  'userId' => 1
]);

fetch()->put(...);
fetch()->patch(...);
fetch()->delete(...);
fetch()->options(...);

response()->json($res->data);
```

*Fetch is still in its early stages and is being actively developed. If you have any issues or suggestions, please feel free to open an issue or a pull request.*

## Installation

You can quickly install leaf fetch with the Leaf CLI

```sh
leaf install fetch
```

Or with composer:

```sh
composer require leafs/fetch
```

## Making several requests at once

`fetch()->all()` sends a list of requests at the same time and waits for all of them. Three calls that take 300 ms each come back in about 300 ms, where calling them one after the other takes 900.

```php
$responses = fetch()->all([
    'users' => 'https://api.example.com/users',
    'orders' => 'https://api.example.com/orders',
]);

$users = $responses['users']->data;
$orders = $responses['orders']->data;
```

Each entry is a url or a full request, and the responses come back under the keys you used. A second argument applies to every request in the list. Its `concurrency` key sets how many run at once, which is 10 unless you change it. The rest of the list waits its turn:

```php
$responses = fetch()->all([
    'profile' => '/me',
    'invite' => [
        'url' => '/invites',
        'method' => 'POST',
        'data' => ['email' => $email],
    ],
], ['timeout' => 5, 'concurrency' => 20]);
```

If any request fails to connect or times out, `all()` throws once the others have finished, the same way a single `fetch()` does. A 404 or a 500 is a response like any other and is not thrown.

## Guarding urls you did not write

When a url comes from somebody else, like a webhook or a callback address a user typed in, turn on `guard` before you call it:

```php
$webhookUrl = request()->get('webhook_url');

$res = fetch([
  'url' => $webhookUrl,
  'guard' => true,
]);

return response()->json($res->data);
```

Without the guard, a user can point your server at itself or at another service on your network, and the request arrives from an address your firewall trusts. A guarded request refuses:

- your app's own hosts (the host of the current request is added for you)
- private and local addresses, and the cloud metadata address
- anything that is not `http` or `https` on port 80 or 443
- urls with a username and password in them

It also checks every redirect the same way, connects to the exact address it checked, and keeps your `Authorization` header from following a redirect to a different host.

A refused url throws a `Leaf\UrlBlockedException`, and a line is written to your error log so you can see that somebody tried:

```php
use Leaf\UrlBlockedException;

try {
  $res = fetch([
    'url' => $webhookUrl,
    'guard' => true,
  ]);
} catch (UrlBlockedException $e) {
  return response()->json(['error' => 'That address is not allowed'], 422);
}
```

You can pass options in place of `true`:

```php
$res = fetch([
  'url' => $webhookUrl,
  'guard' => [
    'ownHosts' => ['example.com', '*.example.com'],
    'allow' => ['hooks.partner.com'],
    'onBlock' => function ($verdict) {
      // $verdict['host'] and $verdict['reason'] tell you who tried what
    },
  ],
]);
```

To check a url without calling it, use the guard directly:

```php
use Leaf\UrlGuard;

$verdict = UrlGuard::check($webhookUrl);

if (!$verdict['allowed']) {
  return response()->json(['error' => $verdict['reason']], 422);
}
```

### What comes back

The server at that url belongs to somebody else, so its answer is as untrusted as the url was. A guarded request reads it under limits:

- reading stops at 1 MiB, so a huge answer cannot fill memory
- the whole request has 30 seconds, unless you set `timeout`
- a compressed answer is handed back as it arrived, because a few bytes on the wire can expand into gigabytes
- cookies from the answer are not kept

Change the limits with `maxBytes` and `maxSeconds`. A webhook answer is usually tiny, so a small cap is a good habit:

```php
$res = fetch([
  'url' => $webhookUrl,
  'method' => 'POST',
  'data' => $payload,
  'guard' => [
    'maxBytes' => 65536,
    'maxSeconds' => 10,
  ],
]);
```

An answer that breaks a limit throws a `Leaf\ResponseBlockedException` with the reason `response_too_large` or `response_too_slow`. It extends `UrlBlockedException`, so one catch covers both, and it reaches `onBlock` the same way.

When you keep a record of a delivery, save the status and a short sample of the body, never the whole thing:

```php
use Leaf\UrlGuard;

$status = $res->status;
$sample = UrlGuard::excerpt($res->data);

db()->insert('webhook_deliveries')->params([
  'status' => $status,
  'response' => $sample,
])->execute();
```

`excerpt()` keeps the first 2,048 characters on one line, turns bytes that are not valid text into a placeholder, and removes the control characters that could forge a log line. A body that fetch already decoded from JSON is turned back into JSON first. It does not escape HTML, so escape the sample wherever you show it.

The guard only covers requests your app makes. A private route that lets callers in by their address still needs to check who is signed in.

## Stay In Touch

- [Twitter](https://twitter.com/leafphp)
- [Join the forum](https://github.com/leafsphp/leaf/discussions/37)
- [Chat on discord](https://discord.com/invite/Pkrm9NJPE3)

## Learning Leaf PHP

- Leaf has a very easy to understand [documentation](https://leafphp.dev) which contains information on all operations in Leaf.
- You can also check out our [youtube channel](https://www.youtube.com/channel/UCllE-GsYy10RkxBUK0HIffw) which has video tutorials on different topics
- You can also learn from [codelabs](https://leafphp.dev/codelabs/) and contribute as well.

## Contributing

We are glad to have you. All contributions are welcome! To get started, familiarize yourself with our [contribution guide](https://leafphp.dev/community/contributing.html) and you'll be ready to make your first pull request 🚀.

To report a security vulnerability, you can reach out to [@mychidarko](https://twitter.com/mychidarko) or [@leafphp](https://twitter.com/leafphp) on twitter. We will coordinate the fix and eventually commit the solution in this project.

## Sponsoring Leaf

We are committed to keeping Leaf open-source and free, but maintaining and developing new features now requires significant time and resources. As the project has grown, so have the costs, which have been mostly covered by the team. To sustain and grow Leaf, we need your help to support full-time maintainers.

You can sponsor Leaf and any of our packages on [open collective](https://opencollective.com/leaf) or check the [contribution page](https://leafphp.dev/support/) for a list of ways to contribute.

And to all our [existing cash/code contributors](https://leafphp.dev#sponsors), we love you all ❤️
