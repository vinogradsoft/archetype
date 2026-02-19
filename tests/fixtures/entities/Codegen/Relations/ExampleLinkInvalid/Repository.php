<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleLinkInvalid;

interface Repository
{
    public function linkUserProject(User $user, Project $project): int;

    public function unlinkUserProject(User $user, Project $project): int;

    public function unlinkUserProjects(User $user, Project $project): int;
}
