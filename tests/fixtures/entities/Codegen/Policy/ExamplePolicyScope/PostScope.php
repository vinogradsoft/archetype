<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExamplePolicyScope;

use Archetype\Policy\PolicyScopeProvider;
use Archetype\Policy\SqlPolicyScope;

final class PostScope implements PolicyScopeProvider
{
    public function __construct(private readonly int $userId)
    {
    }

    public function providePolicyScope(): SqlPolicyScope
    {
        return new SqlPolicyScope(
            'author_id = :abac_user_id',
            ['abac_user_id' => $this->userId]
        );
    }
}

