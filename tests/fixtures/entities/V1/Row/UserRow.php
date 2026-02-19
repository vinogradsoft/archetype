<?php
declare(strict_types=1);

namespace Archetype\V1\Row;

final class UserRow
{
    private int $id;
    private string $username;
    private string $passwordHash;
    private string $uuid;
    private ?string $profileName;
    private ?int $profileAge;
    private ?int $profileId;
    private ?int $profileUserId;
}
