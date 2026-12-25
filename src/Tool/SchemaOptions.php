<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class SchemaOptions
{
    /** @var 'up'|'down' */
    public readonly string $direction;

    /** @var 'up'|'down' */
    public string $oppositeDirection {
        get => $this->direction === 'up' ? 'down' : 'up';
    }

    public function __construct(
        public readonly string $action,
        public readonly ?string $db = null,
        public readonly ?string $schema = null,
        public readonly ?string $out = null,
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        public readonly ?string $prev = null,
        public readonly ?string $verifyChain = null,
        public readonly bool $pretty = false,
        public readonly bool $json = false,
        public readonly bool $sql = false,
        public readonly bool $compatStrict = false,
        public readonly bool $manualStrict = false,
        public readonly bool $idempotentStrict = false,
        public readonly bool $showRollback = false,
        public readonly bool $dryRun = false,
        public readonly bool $preflightOnly = false,
        public readonly bool $rollback = false,
        public readonly bool $allowManual = false,
        public readonly bool $failOnUnapprovedManual = false,
        public readonly ?string $manualApprovalPlan = null,
        public readonly bool $force = false,
        public readonly bool $verify = false,
        public readonly int $lockTimeoutSeconds = 30,
        public readonly string $txScope = 'auto',
        public readonly bool $stopOnError = true,
        public readonly int $retryAttempts = 0,
        public readonly int $retryBaseDelayMs = 50,
        public readonly int $retryMaxDelayMs = 1000,
        public readonly ?string $actor = null,
        /** @var list<string> */
        public readonly array $preHooks = [],
        /** @var list<string> */
        public readonly array $postHooks = [],
        /** @var list<string> */
        public readonly array $hookEnvAllowlist = [],
        /**
         * Hook security policy (apply-only):
         * - any: allow any executable hook path (default, backwards compatible).
         * - repo: allow only hooks within repoRoot.
         * - repo-strict requires readable permissions and a verified owner matching the POSIX effective UID,
         *   including UID 0. It applies repo restrictions and rejects group or other write access.
         */
        public readonly string $hookPolicy = 'any',
        /** @var list<string> */
        public readonly array $hookAllowedRoots = [],
        public readonly int $hookTimeoutSeconds = 300,
        public readonly ?string $reportOut = null,
        public readonly int $statusLimit = 100,
        /** @var list<string> */
        public readonly array $fromMapping = [],
        /** @var list<string> */
        public readonly array $toMapping = [],
    ) {
        $this->direction = $action === 'apply' && $rollback ? 'down' : 'up';
    }
}
