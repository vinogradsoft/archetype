<?php
declare(strict_types=1);

namespace Archetype\V1\User;

class EmailId
{

    private int $id;

    /**
     * @param int $id
     */
    public function __construct(int $id)
    {
        $this->id = $id;
    }

    public function get()
    {
        return $this->id;
    }

    public function next(): EmailId
    {
        return new self(0);
    }

}