<?php
declare(strict_types=1);

namespace Archetype\Database;

interface TokenProvider
{

    public function getToken(): string;

    public function refresh(): void;

    public function getName(): string;
}
