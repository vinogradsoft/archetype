<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\SchemaFixtures;

final class SchemaToolLifecycleTest extends TestCase
{
    use SchemaFixtures;

    public function testManualStrictFailsForRenameCandidate(): void
    {
        [$fromFile, $toFile] = $this->renameCandidateSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Manual migration zones detected');

        $tool->execute(new SchemaOptions(
            action: 'diff',
            from: $fromFile,
            to: $toFile,
            sql: true,
            manualStrict: true
        ));
    }

    public function testIdempotentStrictFailsForNonIdempotentDiff(): void
    {
        [$fromFile, $toFile] = $this->addEmailSnapshots();

        $tool = new SchemaTool(dirname(__DIR__, 2));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Non-idempotent SQL diff');

        $tool->execute(new SchemaOptions(
            action: 'diff',
            from: $fromFile,
            to: $toFile,
            sql: true,
            idempotentStrict: true
        ));
    }
}
