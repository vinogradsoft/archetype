<?php
declare(strict_types=1);

namespace Archetype\V1\User;

class Dna
{

    private int $id;
    private int $userId;
    private string $dnaChains;

    /**
     * @param int $id
     * @param int $userId
     * @param string $dnaChains
     */
    public function __construct(int $id, int $userId, string $dnaChains)
    {
        $this->id = $id;
        $this->userId = $userId;
        $this->dnaChains = $dnaChains;
    }

    public function toVarDump()
    {
        return implode('<br>', [
            '<b>Dna id</b>: ' . $this->id,
            '<b>Dna User id</b>: ' . $this->userId,
            '<b>Dna chains</b>: ' . $this->dnaChains,
        ]);
    }

    /**
     * @return int
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * @return int
     */
    public function getUserId(): int
    {
        return $this->userId;
    }

    /**
     * @return string
     */
    public function getDnaChains(): string
    {
        return $this->dnaChains;
    }

}