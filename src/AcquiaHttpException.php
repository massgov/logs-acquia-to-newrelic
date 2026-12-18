<?php

namespace Massgov\LogsAcquiaToNewrelic;

final class AcquiaHttpException extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly bool $credentialsRejected)
    {
        parent::__construct(sprintf('HTTP %d', $status));
    }
}
