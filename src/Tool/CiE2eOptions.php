<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class CiE2eOptions
{
    /**
     * @param list<string> $requiredTests
     */
    public function __construct(
        public readonly string $testsPath = 'tests/E2E',
        public readonly string $phpunitRelativePath = 'vendor/bin/phpunit',
        public readonly bool $requireBothDbs = true,
        public readonly array $requiredTests = [
            'tests/E2E/DbE2eCrudTest.php',
            'tests/E2E/DbE2eLinkTest.php',
            'tests/E2E/DbE2eOwnedBatchInsertTest.php',
            'tests/E2E/DbE2eOwnedBatchUpdateTest.php',
            'tests/E2E/DbE2eOwnedBatchDeleteTest.php',
            'tests/E2E/DbE2eOwnedBatchDetachTest.php',
            'tests/E2E/DbE2eSelectBatchChunkTest.php',
            'tests/E2E/DbE2eCriteriaPaginationTest.php',
            'tests/E2E/DbE2ePolicyScopeKeysetTest.php',
            'tests/E2E/DbE2eEmbeddableTest.php',
            'tests/E2E/DbE2ePessimisticLockTest.php',
            'tests/E2E/DbE2eInheritanceTest.php',
            'tests/E2E/DbE2eSchemaApplyTest.php',
        ],
    ) {
    }
}
