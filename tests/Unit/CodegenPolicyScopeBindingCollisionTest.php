<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenPolicyScopeBindingCollisionTest extends TestCase
{
    public function testGeneratedCodeDetectsPolicyBindingKeyCollisions(): void
    {
        $compiler = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-policy-scope-keyset.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();

        $guardFound = false;
        foreach ($files as $code) {
            if (
                str_contains($code, 'array_key_exists($__k, $bind)')
                && str_contains($code, 'Policy scope binding key \'{$__k}\' collides with existing bind')
            ) {
                $guardFound = true;
                break;
            }
        }

        $this->assertTrue($guardFound, 'Expected generated code to guard against policy bind key collisions');
    }
}
