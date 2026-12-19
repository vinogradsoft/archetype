<?php
declare(strict_types=1);

namespace Archetype\Database;

/** Connection registration used by the built-in providers. The receiving registry owns the transport. */
interface BuiltInClientRegistrarInterface
{
    /** @param array<string,mixed> $params */
    public function registerPdoPg(string $name, array $params): void;

    /** @param array<string,mixed> $params */
    public function registerPdoMy(string $name, array $params): void;

    /** @param array<string,mixed> $httpCfg */
    public function registerHttp(string $name, array $httpCfg): void;
}
