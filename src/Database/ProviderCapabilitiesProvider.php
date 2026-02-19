<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 * @internal
 * Experimental internal contract. No BC guarantees until v2.
 */
interface ProviderCapabilitiesProvider
{
    public function providerCapabilities(): ProviderCapabilities;
}

