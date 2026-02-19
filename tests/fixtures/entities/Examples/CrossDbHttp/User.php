<?php
declare(strict_types=1);

namespace Archetype\Examples\CrossDbHttp;

final class User
{
    public int $id;
    public string $email;
    public ?Profile $profile = null;
    /** @var Invoice[] */
    public array $invoices = [];
}
