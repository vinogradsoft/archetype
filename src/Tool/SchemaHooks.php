<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Util\SingleLine;

/**
 * @internal Validate both stages before the first script runs. Check the saved signature again at launch.
 * @phpstan-type HookResult array{script:string,stage:string,exitCode:int,durationMs:int,stdout:string,stderr:string}
 */
final readonly class SchemaHooks
{
    private const int CAPTURE_BYTES = 65_536;
    private const int REPORT_BYTES = 512;

    public string $policy;
    /** @var list<string> */
    public array $allowedRoots;
    public int $timeoutSeconds;
    /** @var list<string> */
    private array $envAllowlist;
    /** @var array{pre:list<string>,post:list<string>} */
    private array $scripts;
    /** @var array<string,array{dev:int,ino:int,hash:string}> */
    private array $signatures;

    public function __construct(private HookSecurityPolicy $security, SchemaOptions $options)
    {
        $this->policy = $security->normalizeHookPolicy($options->hookPolicy);
        $this->allowedRoots = $security->normalizeHookAllowedRoots($options->hookAllowedRoots, $this->policy);
        $pre = $security->normalizeHookScripts($options->preHooks, 'pre', $this->policy, $this->allowedRoots);
        $post = $security->normalizeHookScripts($options->postHooks, 'post', $this->policy, $this->allowedRoots);
        $this->scripts = ['pre' => $pre, 'post' => $post];
        $paths = array_unique([...$pre, ...$post]);
        if ($paths !== [] && $options->reportOut !== null && $options->reportOut !== '') {
            SchemaFiles::checkOutput($options->reportOut, $paths);
        }
        $this->envAllowlist = $security->normalizeHookEnvAllowlist($options->hookEnvAllowlist, $this->policy);
        $this->timeoutSeconds = $security->normalizeHookTimeoutSeconds($options->hookTimeoutSeconds, $this->policy);
        $signatures = [];
        foreach ($paths as $script) {
            $signatures[$script] = $security->readHookScriptSignature($script, 'validation');
        }
        $this->signatures = $signatures;
    }

    /**
     * @param 'pre'|'post' $stage
     * @param array<string,mixed> $payload
     * @return list<HookResult>
     */
    public function run(string $stage, array $payload): array
    {
        $results = [];
        $payload = ['action' => 'apply', 'stage' => $stage] + $payload;
        foreach ($this->scripts[$stage] as $script) {
            $results[] = $this->runScript($script, $stage, $payload);
        }
        return $results;
    }

    /**
     * @param array<string,mixed> $payload
     * @return HookResult
     */
    private function runScript(string $script, string $stage, array $payload): array
    {
        // A hook may exit without reading stdin. Prepare its input before starting the process.
        $input = tmpfile();
        if ($input === false) {
            throw new ToolException("Failed to create schema {$stage} hook input", ToolException::EXIT_HOOK);
        }
        try {
            $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($input, $json) !== strlen($json) || !rewind($input)) {
                throw new ToolException("Failed to prepare schema {$stage} hook input", ToolException::EXIT_HOOK);
            }
            $env = $this->security->buildSchemaHookEnv($stage, $payload, $this->envAllowlist, $this->policy);
            $script = $this->security->revalidateHookScriptBeforeExecution(
                $script, $stage, $this->policy, $this->allowedRoots, $this->signatures[$script]
            );
            $start = hrtime(true);
            $process = proc_open([$script], [$input, ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env);
        } finally {
            fclose($input);
        }
        if (!is_resource($process)) {
            throw new ToolException("Failed to start schema {$stage} hook: {$script}", ToolException::EXIT_HOOK);
        }

        try {
            [$stdout, $stderr, $timedOut] = $this->capture($process, $pipes, $start);
        } catch (\Throwable $error) {
            $this->terminate($process);
            throw $error;
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $exitCode = proc_close($process);
        }
        $duration = (int)round((hrtime(true) - $start) / 1_000_000);
        if ($timedOut || $exitCode !== 0) {
            $message = $timedOut
                ? "Schema {$stage} hook timed out after {$this->timeoutSeconds}s ({$script})"
                : "Schema {$stage} hook failed ({$script}, exit={$exitCode})";
            $detail = $stderr !== '' ? $stderr : $stdout;
            throw new ToolException($detail === '' ? $message : "{$message}: {$detail}", ToolException::EXIT_HOOK);
        }
        return [
            'script' => $script,
            'stage' => $stage,
            'exitCode' => $exitCode,
            'durationMs' => $duration,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    /**
     * @param resource $process
     * @param array<int,resource> $pipes
     * @return array{string,string,bool}
     */
    private function capture($process, array $pipes, int|float $start): array
    {
        $buffers = [1 => '', 2 => ''];
        $truncated = [1 => false, 2 => false];
        $deadline = $this->timeoutSeconds > 0 ? $start + $this->timeoutSeconds * 1_000_000_000 : null;
        $timedOut = false;
        foreach ($pipes as $pipe) {
            if (!stream_set_blocking($pipe, false)) {
                throw new ToolException('Failed to configure schema hook output', ToolException::EXIT_HOOK);
            }
        }
        while (true) {
            $remaining = $deadline === null ? 1_000_000_000 : $deadline - hrtime(true);
            if ($remaining <= 0) {
                $timedOut = true;
                $this->terminate($process);
                break;
            }
            $read = array_filter($pipes, static fn($pipe) => !feof($pipe));
            if ($read === []) {
                // EOF is not a process exit. With a deadline, never block in proc_close on a live hook.
                if ($deadline === null || !proc_get_status($process)['running']) {
                    break;
                }
                usleep(min(10_000, (int)ceil($remaining / 1000)));
                continue;
            }
            $write = $except = null;
            $wait = (int)min(1_000_000, ceil($remaining / 1000));
            $ready = @stream_select($read, $write, $except, intdiv($wait, 1_000_000), $wait % 1_000_000);
            if ($ready === false) {
                throw new ToolException('Failed to wait for schema hook output', ToolException::EXIT_HOOK);
            }
            foreach ($read as $index => $stream) {
                $chunk = fread($stream, 8192);
                if ($chunk === false) {
                    throw new ToolException('Failed to read schema hook output', ToolException::EXIT_HOOK);
                }
                // Drain both pipes even after the capture limit so a verbose hook can finish.
                $available = self::CAPTURE_BYTES - strlen($buffers[$index]);
                if (strlen($chunk) > $available) {
                    $truncated[$index] = true;
                    $chunk = substr($chunk, 0, $available);
                }
                $buffers[$index] .= $chunk;
            }
        }
        return [
            SingleLine::format(trim($buffers[1]), self::REPORT_BYTES, $truncated[1]),
            SingleLine::format(trim($buffers[2]), self::REPORT_BYTES, $truncated[2]),
            $timedOut,
        ];
    }

    /** @param resource $process */
    private function terminate($process): void
    {
        foreach ([15, 9] as $signal) {
            if (!proc_get_status($process)['running']) {
                return;
            }
            @proc_terminate($process, $signal);
            if ($signal === 15) {
                usleep(100_000);
            }
        }
    }
}
