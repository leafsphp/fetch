<?php

namespace Leaf;

/**
 * Thrown when the URL guard refuses a url
 */
class UrlBlockedException extends \Exception
{
    /**
     * Why the url was refused, like 'own_host' or 'blocked_address'
     */
    public string $reason;

    /**
     * The full verdict from the guard
     */
    public array $verdict;

    public function __construct(array $verdict)
    {
        $this->verdict = $verdict;
        $this->reason = $verdict['reason'];

        // the path and query are left out, because they can hold tokens
        parent::__construct(sprintf(
            'Fetch: refused to call %s (%s)',
            $verdict['host'] ?? 'this url',
            $verdict['reason']
        ));
    }
}
