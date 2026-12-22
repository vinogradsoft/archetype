<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Policy\PolicyLabel;

final class SchemaApplyPolicy
{
    /** @internal Validate the command's execution settings independently of the opt-in production profile. */
    public static function transactionScope(SchemaOptions $options): string
    {
        $scope = strtolower(trim($options->txScope));
        if ($scope === '') {
            $scope = 'auto';
        }
        if (!in_array($scope, ['auto', 'all', 'none'], true)) {
            throw new ToolException('Invalid --tx-scope, expected auto|all|none', ToolException::EXIT_INVALID_INPUT);
        }
        if (!$options->stopOnError && $scope !== 'none') {
            throw new ToolException('--continue-on-error requires --tx-scope=none', ToolException::EXIT_INVALID_INPUT);
        }
        if (!$options->stopOnError && $options->retryAttempts > 0) {
            throw new ToolException('--retry requires stop-on-error policy', ToolException::EXIT_INVALID_INPUT);
        }
        if ($options->retryMaxDelayMs > 0 && $options->retryBaseDelayMs > $options->retryMaxDelayMs) {
            throw new ToolException('--retry-base-ms cannot be greater than --retry-max-ms', ToolException::EXIT_INVALID_INPUT);
        }
        return $scope;
    }

    public static function assertProductionSafe(SchemaOptions $options, string $target = 'default'): void
    {
        PolicyLabel::validate($target, 'schema apply policy target');

        $violation = self::productionViolation($options);
        if ($violation === null) {
            return;
        }

        throw new \RuntimeException(sprintf(
            'Unsafe production schema apply policy (%s): %s',
            $target,
            $violation
        ));
    }

    public static function isProductionSafe(SchemaOptions $options): bool
    {
        return self::productionViolation($options) === null;
    }

    public static function productionViolation(SchemaOptions $options): ?string
    {
        if ($options->action !== 'apply') {
            return "action must be 'apply'";
        }

        if ($options->allowManual) {
            return '--allow-manual must be disabled in production';
        }

        if ($options->force) {
            return '--force must be disabled in production';
        }

        if (!$options->failOnUnapprovedManual) {
            return '--fail-on-unapproved-manual must be enabled in production';
        }

        $manualPlanViolation = self::manualApprovalPlanViolation($options->manualApprovalPlan);
        if ($manualPlanViolation !== null) {
            return $manualPlanViolation;
        }

        if ($options->hookPolicy !== 'repo-strict') {
            return "--hook-policy must be 'repo-strict' in production";
        }

        $hookAllowRootsViolation = self::hookAllowRootsViolation($options->hookAllowedRoots);
        if ($hookAllowRootsViolation !== null) {
            return $hookAllowRootsViolation;
        }

        if ($options->hookTimeoutSeconds <= 0) {
            return '--hook-timeout must be greater than 0 in production';
        }

        if (!$options->stopOnError) {
            return '--continue-on-error must be disabled in production';
        }

        return null;
    }

    private static function manualApprovalPlanViolation(?string $plan): ?string
    {
        if ($plan === null || trim($plan) === '') {
            return '--manual-approval-plan is required in production';
        }
        if ($plan !== trim($plan)) {
            return '--manual-approval-plan must not contain leading/trailing whitespace in production';
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $plan) === 1) {
            return '--manual-approval-plan contains control characters in production';
        }

        return null;
    }

    /**
     * @param array<int,mixed> $roots
     */
    private static function hookAllowRootsViolation(array $roots): ?string
    {
        $hasNonEmpty = false;
        foreach ($roots as $root) {
            if (!is_string($root)) {
                return '--hook-allow-root entries must be non-empty strings in production';
            }
            if ($root === '') {
                return '--hook-allow-root entries must be non-empty strings in production';
            }
            if ($root !== trim($root)) {
                return '--hook-allow-root entries must not contain leading/trailing whitespace in production';
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $root) === 1) {
                return '--hook-allow-root entries must not contain control characters in production';
            }
            $hasNonEmpty = true;
        }
        if (!$hasNonEmpty) {
            return '--hook-allow-root must include at least one directory in production';
        }

        return null;
    }
}
