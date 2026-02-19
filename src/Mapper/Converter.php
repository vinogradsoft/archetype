<?php
declare(strict_types=1);

namespace Archetype\Mapper;

interface Converter
{

    /**
     * @param mixed $value
     * @return mixed
     */
    public function to(mixed $value): mixed;

}