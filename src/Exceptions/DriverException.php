<?php

namespace Doppar\Compass\Exceptions;

class DriverException extends CompassException
{
    /**
     * @param string $message
     * @param int $status
     * @param \Throwable|null $previous
     */
    public function __construct(string $message, public readonly int $status = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $status, $previous);
    }
}
