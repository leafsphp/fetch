<?php

namespace Leaf;

/**
 * Thrown when a guarded request stops reading an answer because it was too
 * large or took too long. It is a UrlBlockedException, so one catch covers
 * both a refused url and a refused answer.
 */
class ResponseBlockedException extends UrlBlockedException
{
    public function __construct(array $verdict)
    {
        parent::__construct($verdict);

        $this->message = sprintf(
            'Fetch: stopped reading the answer from %s (%s)',
            $verdict['host'] ?? 'this url',
            $verdict['reason']
        );
    }
}
