<?php

namespace Massgov\LogsAcquiaToNewrelic;

final class AcquiaHttpException extends \RuntimeException
{
    public function __construct(int $status, public readonly bool $credentialsRejected)
    {
        parent::__construct(sprintf('HTTP %d', $status));
    }
}
