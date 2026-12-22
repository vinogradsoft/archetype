<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\AfterCommitException;
use Archetype\Database\RetryPolicy;
use PHPUnit\Framework\TestCase;

final class RetryPolicyTest extends TestCase
{
    public function testDriverCodesMatchExactlyAfterTrimmingAndIgnoreZero(): void
    {
        $policy = new RetryPolicy(sqlStates: [], driverCodes: [0, '0', '', 1213, ' 1213 ', '01205']);
        self::assertTrue($policy->isRetriable(new \RuntimeException('deadlock', 1213)));
        self::assertFalse($policy->isRetriable(new \RuntimeException('no code')));
        self::assertFalse($policy->isRetriable(new \RuntimeException('different code', 1205)));
        $exception = new \PDOException();
        $exception->errorInfo = ['HY000', '01205'];
        self::assertTrue($policy->isRetriable($exception));
    }

    public function testDetectsSqlStateFromException(): void
    {
        $policy = new RetryPolicy(maxRetries: 1, baseDelayMs: 0, maxDelayMs: 0, jitter: 0.0);
        $ex = new \PDOException('serialization failure', 0);
        $ex->errorInfo = ['40001', null, 'serialization failure'];

        $this->assertTrue($policy->isRetriable($ex));
    }

    public function testDetectsDriverCode(): void
    {
        $policy = new RetryPolicy(maxRetries: 1, baseDelayMs: 0, maxDelayMs: 0, jitter: 0.0);
        $ex = new \PDOException('deadlock found', 0);
        $ex->errorInfo = ['HY000', 1213, 'deadlock found'];

        $this->assertTrue($policy->isRetriable($ex));
    }

    public function testWrappedAfterCommitErrorsNeverQualifyForReplay(): void
    {
        $policy = RetryPolicy::forDeadlocks();
        $failure = new AfterCommitException(new \RuntimeException('hook failed', 40001));
        self::assertFalse($policy->shouldRetry(new \RuntimeException('wrapped', 0, $failure), 0));
    }

    public function testShouldRetryHonorsMaxRetries(): void
    {
        $policy = new RetryPolicy(maxRetries: 1, baseDelayMs: 0, maxDelayMs: 0, jitter: 0.0);
        $ex = new \PDOException('serialization failure', 0);
        $ex->errorInfo = ['40001', null, 'serialization failure'];

        $this->assertTrue($policy->shouldRetry($ex, 0));
        $this->assertFalse($policy->shouldRetry($ex, 1));
    }

    public function testDelayUsesBackoff(): void
    {
        $policy = new RetryPolicy(maxRetries: 2, baseDelayMs: 10, maxDelayMs: 25, jitter: 0.0);

        $this->assertSame(10, $policy->delayMs(0));
        $this->assertSame(20, $policy->delayMs(1));
        $this->assertSame(25, $policy->delayMs(2));
    }
}
