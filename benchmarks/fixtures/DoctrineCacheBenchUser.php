<?php
declare(strict_types=1);

namespace Archetype\Bench\Doctrine;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'archetype_l2_bench_users')]
#[ORM\Cache(usage: 'READ_WRITE', region: 'bench.users.entity')]
final class DoctrineCacheBenchUser
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    public int $id;

    #[ORM\Column(type: 'string', length: 255)]
    public string $name;
}
