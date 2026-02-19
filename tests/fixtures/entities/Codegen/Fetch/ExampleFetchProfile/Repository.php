<?php
declare(strict_types=1);

namespace Archetype\Codegen\Fetch\ExampleFetchProfile;

interface Repository
{
    public function getUser(int $id): User;

    public function getProfileByUserId(int $id): Profile;
}
