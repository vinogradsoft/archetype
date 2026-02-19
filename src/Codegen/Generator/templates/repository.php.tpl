<?php
declare(strict_types=1);

namespace {{namespace}};

final class {{class}} implements {{interfaceFqcn}}
{
    public function __construct(
        private readonly {{mapperShort}} $mapper
    ) {}

{{body}}
}
