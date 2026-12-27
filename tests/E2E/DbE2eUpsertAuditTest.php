<?php
declare(strict_types=1);

namespace Test\E2E;

use PHPUnit\Framework\TestCase;
use Test\Support\AuditUpsert;
use Test\Support\ServerDatabase;

/** @group security */
final class DbE2eUpsertAuditTest extends TestCase
{
    public function testPostgresPreservesCreationOnConflict(): void
    {
        AuditUpsert::check(ServerDatabase::registry('pgsql'));
    }

    public function testMysqlPreservesCreationOnDuplicateKey(): void
    {
        AuditUpsert::check(ServerDatabase::registry('mysql'));
    }
}
