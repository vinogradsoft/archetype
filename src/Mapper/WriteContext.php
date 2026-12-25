<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/** The authorized values for one scheduled graph, including its children and retries. */
final readonly class WriteContext
{
    public int|string|bool|float|null $tenant;
    public int|string|bool|float|null $actor;

    public function __construct(private SessionContext $session)
    {
        $this->tenant = $session->tenant;
        $this->actor = $session->actor;
    }

    public function assertSession(SessionContext $session): void
    {
        if ($this->session !== $session) {
            throw new \LogicException('Write context belongs to another session.');
        }
    }

    public function checkTenant(mixed $value, bool $required = false): void
    {
        if (($required || $value !== null) && $value !== $this->tenant) {
            throw new \LogicException('Entity tenant does not match the session tenant.');
        }
    }
}
