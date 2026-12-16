<?php

namespace App\Support;

use RuntimeException;

final class RestoreException extends RuntimeException
{
    public const STATE_UNTOUCHED = 'untouched';

    public const STATE_DB_ROLLED_BACK = 'db_rolled_back';

    public const STATE_COMPENSATED_ROLLED_BACK = 'compensated_rolled_back';

    public const STATE_INCONSISTENT_REQUIRES_RECOVERY = 'inconsistent_requires_recovery';

    public function __construct(
        string $message,
        public readonly string $recoveryState = self::STATE_UNTOUCHED,
        public readonly ?string $preRestoreSnapshotPath = null,
        public readonly ?string $journalPath = null,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }
}
