<?php
declare(strict_types=1);

namespace Archetype\Policy;

interface PolicyScopeProvider
{
    public function providePolicyScope(): SqlPolicyScope;
}

