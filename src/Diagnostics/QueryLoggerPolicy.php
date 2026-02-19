<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

final class QueryLoggerPolicy
{
    public static function assertProductionSafe(?callable $logger, string $context = 'default'): void
    {
        $context = self::validateContextLabel($context);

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
            && count($logger) === 2
            && $logger[0] instanceof QueryLogger
            && is_string($logger[1])
            && $logger[1] === '__invoke'
        ) {
            return $logger[0];
        }

        return null;
    }

    private static function validateContextLabel(string $context): string
    {
        if ($context === '') {
            throw new \RuntimeException(
                'Invalid query logger policy context: must be non-empty printable label'
            );
        }
        if ($context !== trim($context)) {
            throw new \RuntimeException(
                'Invalid query logger policy context: leading/trailing whitespace is not allowed'
            );
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $context) === 1) {
            throw new \RuntimeException(
                'Invalid query logger policy context: control characters are not allowed'
            );
        }
        if (strlen($context) > 128) {
            throw new \RuntimeException(
                'Invalid query logger policy context: length must be <= 128'
            );
        }

        return $context;
    }
}
