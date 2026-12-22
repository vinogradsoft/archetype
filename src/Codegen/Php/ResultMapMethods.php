<?php
declare(strict_types=1);

namespace Archetype\Codegen\Php;

/** @internal The validator and the PHP writers use the same names for a mapped type. */
final readonly class ResultMapMethods
{
    public string $build;
    public string $hydrate;
    public string $assertType;
    public string $builder;
    public string $hydrator;
    public string $attach;
    public string $merge;
    public string $snapshot;
    public string $insertGraph;
    public string $updateGraph;
    public string $updateGraphFields;
    public string $updateSelf;
    public string $updateFields;
    public string $supportsUpdateFields;
    public string $updateFieldsAllowlist;
    public string $deleteGraph;
    public string $persistMissingId;

    public function __construct(string $type)
    {
        $short = GeneratedNames::shortClass($type);
        $this->build = 'buildFor' . $short;
        $this->hydrate = 'hydrateFor' . $short;
        $this->assertType = 'assertTypeFor' . $short;
        $this->builder = 'builder' . $short;
        $this->hydrator = 'hydrator' . $short;
        $this->attach = 'attach' . $short;
        $this->merge = 'merge' . $short;
        $this->snapshot = 'snapshot' . $short;
        $this->insertGraph = 'insert' . $short . 'Graph';
        $this->updateGraph = 'update' . $short . 'Graph';
        $this->updateGraphFields = 'update' . $short . 'GraphFields';
        $this->updateSelf = 'update' . $short . 'Self';
        $this->updateFields = 'update' . $short . 'Fields';
        $this->supportsUpdateFields = 'supportsUpdate' . $short . 'Fields';
        $this->updateFieldsAllowlist = 'update' . $short . 'FieldsAllowlist';
        $this->deleteGraph = 'delete' . $short . 'Graph';
        $this->persistMissingId = 'persist' . $short . 'MissingId';
    }
}
