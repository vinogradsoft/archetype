<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class SchemaApplyPolicy
{
    public static function assertProductionSafe(SchemaOptions $options, string $target = 'default'): void
    {
        $target = self::validateTargetLabel($target);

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

    private static function validateTargetLabel(string $target): string
    {
        if ($target === '') {
            throw new \RuntimeException(
                'Invalid schema apply policy target: must be non-empty printable label'
            );
        }
        if ($target !== trim($target)) {
            throw new \RuntimeException(
                'Invalid schema apply policy target: leading/trailing whitespace is not allowed'
            );
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $target) === 1) {
            throw new \RuntimeException(
                'Invalid schema apply policy target: control characters are not allowed'
            );
        }
        if (strlen($target) > 128) {
            throw new \RuntimeException(
                'Invalid schema apply policy target: length must be <= 128'
            );
        }

        return $target;
    }
}
