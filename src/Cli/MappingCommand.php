<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\MappingInput;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/** @internal The three consumers of the mapping compiler use identical build options. */
abstract class MappingCommand extends ScriptCommand
{
    protected function addMappingOptions(bool $xmlOnly = false): void
    {
        $inputs = $xmlOnly ? 'XML file or directory with XML mappings' : 'XML file or directory with mappings or PHP mapper interfaces';
        $this
            ->addOption('in', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, $inputs . '. Repeat in merge order.')
            ->addOption('autoload', null, InputOption::VALUE_REQUIRED, 'Path to composer autoload.php')
            ->addOption('autoload-policy', null, InputOption::VALUE_REQUIRED, 'Autoload policy: repo|any', 'repo')
            ->addOption('interface', null, InputOption::VALUE_REQUIRED, 'Override interface FQCN from XML')
            ->addOption('profile', null, InputOption::VALUE_REQUIRED, 'Select SQL profile (compile-time)')
            ->addOption('dialect', null, InputOption::VALUE_REQUIRED, 'Target database for all inputs: auto|pg|mysql|mariadb|sqlite', 'auto')
            ->addOption('fetch-profile', null, InputOption::VALUE_REQUIRED, 'Select fetch profile for relations (compile-time)');
    }

    /**
     * @return array{inputPaths:list<string>,autoloadPath:?string,interface:?string,profile:?string,
     *     fetchProfile:?string,autoloadPolicy:string,dialect:string}
     */
    protected function mappingArguments(InputInterface $input): array
    {
        $paths = (array)$input->getOption('in');
        if ($paths === []) {
            throw new ToolException('Missing required option --in');
        }
        MappingInput::assertPathList($paths, ToolException::EXIT_GENERIC);
        return [
            'inputPaths' => $paths,
            'autoloadPath' => $this->optionOrNull($input, 'autoload'),
            'interface' => $this->optionOrNull($input, 'interface'),
            'profile' => $this->optionOrNull($input, 'profile'),
            'fetchProfile' => $this->optionOrNull($input, 'fetch-profile'),
            'autoloadPolicy' => (string)$input->getOption('autoload-policy'),
            'dialect' => (string)$input->getOption('dialect'),
        ];
    }
}
