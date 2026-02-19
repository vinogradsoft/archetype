<?php
declare(strict_types=1);

namespace Archetype\V1\User;

interface Identity
{

    /**
     * @return int|string
     */
    public function toAssociatedId(): int|string;

}