<?php
declare(strict_types=1);

namespace Archetype\Database;

/** A provider can install factories, built-in connections and read/write routers. */
interface ClientRegistrationInterface extends ClientRegistrarInterface, BuiltInClientRegistrarInterface
{
    public function registerReadWrite(
        string $name,
        string $primaryName,
        ?string $replicaName = null,
        float $stickySeconds = 1.0,
    ): void;
}
