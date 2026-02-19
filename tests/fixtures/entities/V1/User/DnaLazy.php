<?php
declare(strict_types=1);

namespace Archetype\V1\User;

class DnaLazy extends Dna
{

    private UserMapper|null $loader2546846 = null;
    private int|null $filedValue2546846 = null;

    public function toVarDump()
    {
        $this->loader2546846?->loadDna($this, $this->filedValue2546846);
        return parent::toVarDump();
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     * @see \Archetype\V1\User\Dna::getId
     *
     * @inheritDoc
     */
    public function getId(): int
    {
        $this->loader2546846?->loadDna($this, $this->filedValue2546846);
        return parent::getId();
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     * @see \Archetype\V1\User\Dna::getUserId
     *
     * @inheritDoc
     */
    public function getUserId(): int
    {
        $this->loader2546846?->loadDna($this, $this->filedValue2546846);
        return parent::getUserId();
    }

    /**
     * WARNING! This is a generated method.
     * Manually changing the method will lead to a temporary effect or to system errors.
     * @see \Archetype\V1\User\Dna::getDnaChains
     *
     * @inheritDoc
     */
    public function getDnaChains(): string
    {
        $this->loader2546846?->loadDna($this, $this->filedValue2546846);
        return parent::getDnaChains();
    }

}