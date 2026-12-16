<?php

namespace Archetype\Mapper;

class OperationState
{

    public const STATUS_INSERT = 'INSERT';
    public const STATUS_UPDATE = 'UPDATE';
    public const STATUS_DELETE = 'DELETE';
    public const STATUS_NO_PROCESS = 'NO_PROCESS';

    /** @var array<int, string> */
    private array $statuses = [];

    /**
     * @param object $entity
     * @return string
     */
    public function getStatus(object $entity): string
    {
        return $this->statuses[spl_object_id($entity)] ?? self::STATUS_NO_PROCESS;
    }

    /**
     * @param object $entity
     * @return void
     */
    public function addToInsertionProcess(object $entity): void
    {
        $this->statuses[spl_object_id($entity)] = self::STATUS_INSERT;
    }

}
