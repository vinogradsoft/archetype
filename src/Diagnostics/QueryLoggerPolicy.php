<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Policy\PolicyLabel;

final class QueryLoggerPolicy
{
    public static function assertProductionSafe(?callable $logger, string $context = 'default'): void
    {
        PolicyLabel::validate($context, 'query logger policy context');

        $violation = self::productionViolation($logger);
        if ($violation === null) {
            return;
        }

        throw new \RuntimeException(sprintf(
            'Unsafe production query logger policy (%s): %s',
            $context,
            $violation
        ));
    }

    public static function isProductionSafe(?callable $logger): bool
    {
        return self::productionViolation($logger) === null;
    }

    public static function productionViolation(?callable $logger): ?string
    {
        if ($logger === null) {
            // No logging sink means no bind leakage path.
            return null;
        }

        $queryLogger = self::extractQueryLogger($logger);
        if ($queryLogger === null) {
            return 'logger must be QueryLogger (or QueryLogger::__invoke callable) to enforce redaction contract';
        }

        if (!$queryLogger->isBindRedactionEnabled()) {
            return 'bind redaction is disabled (use QueryLogger::forProduction(...) or configure bindRedactor)';
        }

        return null;
    }

    private static function extractQueryLogger(callable $logger): ?QueryLogger
    {
        if ($logger instanceof QueryLogger) {
            return $logger;
        }

        if (
            is_array($logger)
            && $logger[0] instanceof QueryLogger
            && $logger[1] === '__invoke'
        ) {
            return $logger[0];
        }

        return null;
    }
}
