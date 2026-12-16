<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaApplyPolicy;
use Archetype\Tool\SchemaOptions;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SchemaApplyPolicyTest extends TestCase
{
    public function testProductionPolicyAcceptsStrictProfile(): void
    {
        $options = $this->strictOptions();

        self::assertTrue(SchemaApplyPolicy::isProductionSafe($options));
        SchemaApplyPolicy::assertProductionSafe($options, 'db-main');
        self::assertNull(SchemaApplyPolicy::productionViolation($options));
    }

    public function testProductionPolicyRejectsNonApplyAction(): void
    {
        $options = $this->strictOptions(['action' => 'diff']);

        self::assertFalse(SchemaApplyPolicy::isProductionSafe($options));
        self::assertSame(
            "action must be 'apply'",
            SchemaApplyPolicy::productionViolation($options)
        );
    }

    public function testProductionPolicyRejectsNonCanonicalActionVariants(): void
    {
        $variants = ['Apply', 'APPLY', ' apply', 'apply ', "apply\t", "apply\n"];
        foreach ($variants as $variant) {
            $options = $this->strictOptions(['action' => $variant]);
            self::assertSame(
                "action must be 'apply'",
                SchemaApplyPolicy::productionViolation($options),
                "Expected action variant '{$variant}' to be rejected"
            );
        }
    }

    public function testProductionPolicyRejectsDangerousOverrides(): void
    {
        $allowManual = $this->strictOptions(['allowManual' => true]);
        self::assertSame(
            '--allow-manual must be disabled in production',
            SchemaApplyPolicy::productionViolation($allowManual)
        );

        $force = $this->strictOptions(['force' => true]);
        self::assertSame(
            '--force must be disabled in production',
            SchemaApplyPolicy::productionViolation($force)
        );
    }

    public function testProductionPolicyRejectsMissingManualApprovalGuard(): void
    {
        $missingFlag = $this->strictOptions(['failOnUnapprovedManual' => false]);
        self::assertSame(
            '--fail-on-unapproved-manual must be enabled in production',
            SchemaApplyPolicy::productionViolation($missingFlag)
        );

        $missingPlan = $this->strictOptions(['manualApprovalPlan' => '  ']);
        self::assertSame(
            '--manual-approval-plan is required in production',
            SchemaApplyPolicy::productionViolation($missingPlan)
        );

        $leadingSpace = $this->strictOptions(['manualApprovalPlan' => ' plan.json']);
        self::assertSame(
            '--manual-approval-plan must not contain leading/trailing whitespace in production',
            SchemaApplyPolicy::productionViolation($leadingSpace)
        );

        $controlChar = $this->strictOptions(['manualApprovalPlan' => "plan\njson"]);
        self::assertSame(
            '--manual-approval-plan contains control characters in production',
            SchemaApplyPolicy::productionViolation($controlChar)
        );
    }

    public function testProductionPolicyRejectsHookProfileViolations(): void
    {
        $wrongPolicy = $this->strictOptions(['hookPolicy' => 'repo']);
        self::assertSame(
            "--hook-policy must be 'repo-strict' in production",
            SchemaApplyPolicy::productionViolation($wrongPolicy)
        );

        $noRoots = $this->strictOptions(['hookAllowedRoots' => []]);
        self::assertSame(
            '--hook-allow-root must include at least one directory in production',
            SchemaApplyPolicy::productionViolation($noRoots)
        );

        $disabledTimeout = $this->strictOptions(['hookTimeoutSeconds' => 0]);
        self::assertSame(
            '--hook-timeout must be greater than 0 in production',
            SchemaApplyPolicy::productionViolation($disabledTimeout)
        );

        $invalidRoots = $this->strictOptions(['hookAllowedRoots' => ['./scripts/hooks', 123]]);
        self::assertSame(
            '--hook-allow-root entries must be non-empty strings in production',
            SchemaApplyPolicy::productionViolation($invalidRoots)
        );

        $emptyRootEntry = $this->strictOptions(['hookAllowedRoots' => ['./scripts/hooks', '']]);
        self::assertSame(
            '--hook-allow-root entries must be non-empty strings in production',
            SchemaApplyPolicy::productionViolation($emptyRootEntry)
        );

        $rootWithWhitespace = $this->strictOptions(['hookAllowedRoots' => ['./scripts/hooks', ' ./scripts/extra']]);
        self::assertSame(
            '--hook-allow-root entries must not contain leading/trailing whitespace in production',
            SchemaApplyPolicy::productionViolation($rootWithWhitespace)
        );

        $rootWithControlChars = $this->strictOptions(['hookAllowedRoots' => ['./scripts/hooks', "./scripts/\0extra"]]);
        self::assertSame(
            '--hook-allow-root entries must not contain control characters in production',
            SchemaApplyPolicy::productionViolation($rootWithControlChars)
        );
    }

    public function testProductionPolicyRejectsNonCanonicalHookPolicyVariants(): void
    {
        $variants = ['REPO-STRICT', ' repo-strict', 'repo-strict ', "repo-strict\t", 'repo_strict'];
        foreach ($variants as $variant) {
            $options = $this->strictOptions(['hookPolicy' => $variant]);
            self::assertSame(
                "--hook-policy must be 'repo-strict' in production",
                SchemaApplyPolicy::productionViolation($options),
                "Expected hookPolicy variant '{$variant}' to be rejected"
            );
        }
    }

    public function testProductionPolicyRejectsContinueOnErrorMode(): void
    {
        $options = $this->strictOptions(['stopOnError' => false]);

        self::assertSame(
            '--continue-on-error must be disabled in production',
            SchemaApplyPolicy::productionViolation($options)
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe production schema apply policy (db-main)');
        SchemaApplyPolicy::assertProductionSafe($options, 'db-main');
    }

    public function testProductionPolicyRejectsInvalidTargetLabels(): void
    {
        $options = $this->strictOptions();
        $invalid = [
            '',
            ' db-main',
            'db-main ',
            "db-main\nprod",
            str_repeat('x', 129),
        ];

        foreach ($invalid as $target) {
            try {
                SchemaApplyPolicy::assertProductionSafe($options, $target);
                self::fail("Expected invalid target '{$target}' to be rejected");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('Invalid schema apply policy target', $e->getMessage());
            }
        }
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function strictOptions(array $overrides = []): SchemaOptions
    {
        return new SchemaOptions(
            action: (string)($overrides['action'] ?? 'apply'),
            db: (string)($overrides['db'] ?? 'pg'),
            from: (string)($overrides['from'] ?? 'schema-old.json'),
            to: (string)($overrides['to'] ?? 'schema-new.json'),
            allowManual: (bool)($overrides['allowManual'] ?? false),
            failOnUnapprovedManual: (bool)($overrides['failOnUnapprovedManual'] ?? true),
            manualApprovalPlan: isset($overrides['manualApprovalPlan'])
                ? (string)$overrides['manualApprovalPlan']
                : 'plan.json',
            force: (bool)($overrides['force'] ?? false),
            stopOnError: (bool)($overrides['stopOnError'] ?? true),
            hookPolicy: (string)($overrides['hookPolicy'] ?? 'repo-strict'),
            hookAllowedRoots: (array)($overrides['hookAllowedRoots'] ?? ['./scripts/hooks']),
            hookTimeoutSeconds: (int)($overrides['hookTimeoutSeconds'] ?? 120)
        );
    }
}
