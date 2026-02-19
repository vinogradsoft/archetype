<?php
declare(strict_types=1);

namespace Archetype\Examples\CrossDbHttp;

interface Repository
{
    public function getUser(int $id): User;

    /** @return Invoice[] */
    public function findInvoicesByUserId(int $id): array;

    public function getProfileByUserId(int $id): Profile;
}
