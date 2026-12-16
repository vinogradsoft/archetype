<?php
declare(strict_types=1);

namespace Test\Integration;

use PHPUnit\Framework\TestCase;

final class ComposerCliTest extends TestCase
{
    public function testProxyUsesTheConsumerAutoloaderAndProjectRoot(): void
    {
        $project = sys_get_temp_dir() . '/archetype-consumer-' . bin2hex(random_bytes(6));
        $package = dirname(__DIR__, 2);
        mkdir($project . '/vendor/composer', 0700, true);
        try {
            // Supply the same entry point as Composer's vendor/bin proxy, in a fresh PHP process.
            file_put_contents($project . '/proxy.php', <<<'PHP'
<?php
$GLOBALS['_composer_autoload_path'] = __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/archetype';
PHP);
            copy($package . '/bin/archetype', $project . '/archetype');
            $bootstrap = '<?php require ' . var_export($package . '/vendor/autoload.php', true) . ";\n";
            file_put_contents($project . '/vendor/autoload.php', $bootstrap . <<<'PHP'
(new Composer\Autoload\ClassLoader(__DIR__))->register(true);
PHP);
            file_put_contents($project . '/vendor/composer/installed.php', <<<'PHP'
<?php
return ['root' => ['install_path' => dirname(__DIR__, 2)], 'versions' => []];
PHP);
            file_put_contents($project . '/sample.xml', <<<'XML'
<mapper namespace="Demo\Weather" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="mapper.xsd">
  <select id="temperature" resultType="array">SELECT 15 AS degrees_c</select>
</mapper>
XML);
            $command = [
                PHP_BINARY, $project . '/proxy.php', 'codegen',
                '--in', $project . '/sample.xml',
                '--autoload', $project . '/vendor/autoload.php', '--dry-run',
            ];
            exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $lines, $exit);
            $output = implode("\n", $lines);
            self::assertSame(0, $exit, $output);
            self::assertStringContainsString('into ' . realpath($project) . '/src', $output);
            self::assertDirectoryDoesNotExist($project . '/src');
        } finally {
            foreach (['proxy.php', 'archetype', 'vendor/autoload.php', 'vendor/composer/installed.php', 'sample.xml'] as $file) {
                if (is_file($project . '/' . $file)) {
                    unlink($project . '/' . $file);
                }
            }
            rmdir($project . '/vendor/composer');
            rmdir($project . '/vendor');
            rmdir($project);
        }
    }
}
