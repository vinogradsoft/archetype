<?php
declare(strict_types=1);

namespace Archetype\Mapper;

interface FastPathWriteGraphMapper
{
    public const OP_INSERT = 'insert';
    public const OP_UPDATE = 'update';
    public const OP_DELETE = 'delete';

    /**
     *
     * @param self::OP_* $operation
     * @param array<string, bool>|null $fields
     */
    public function supportsSingleStatementFastPath(object $entity, string $operation, ?array $fields = null): bool;
}

