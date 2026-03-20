#!/usr/bin/env php
<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$php = PHP_BINARY;

$baselinePath = getenv('PERF_BASELINE') ?: __DIR__ . '/l2-perf-baseline.json';
$record = in_array('--record', $argv, true) || envBool('PERF_RECORD', false);
$smoke = in_array('--smoke', $argv, true) || envBool('PERF_SMOKE', false);
$maxIncreasePct = envFloat('PERF_MAX_INCREASE_PCT', 20.0);
$maxCpuIncreasePct = envFloat('PERF_MAX_CPU_INCREASE_PCT', $maxIncreasePct);
$maxMemIncreasePct = envFloat('PERF_MAX_MEM_INCREASE_PCT', $maxIncreasePct);
$maxMemKb = envFloat('PERF_MAX_MEM_KB', -1.0);
$labelsOnly = envList('PERF_LABELS');
$labelsIgnore = envList('PERF_IGNORE');

$bench = runBench($php, $root . '/benchmarks/bench-l2.php');
if ($bench['exit'] !== 0) {
    fwrite(STDERR, $bench['stderr'] ?: $bench['stdout']);
    exit($bench['exit']);
}

$current = [
    'generatedAt' => date(DATE_ATOM),
    'benchDb' => $bench['benchDb'],
    'env' => $bench['env'],
    'bench' => $bench['rows'],
];

if ($record) {
    file_put_contents(
        $baselinePath,
        json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL
    );
    echo "Recorded baseline to {$baselinePath}\n";
    exit(0);
}

if ($smoke) {
    $requestedBackends = envListDefault('BENCH_L2_BACKENDS', ['array', 'redis', 'memcached']);
    $failures = smokeCheckSuite($current['bench'] ?? [], $requestedBackends);
    if ($failures !== []) {
        foreach ($failures as $line) {
            fwrite(STDERR, $line . "\n");
        }
        exit(1);
    }

    echo "L2 perf smoke OK\n";
    exit(0);
}

if (!is_file($baselinePath)) {
    fwrite(STDERR, "Baseline not found: {$baselinePath}\n");
    fwrite(STDERR, "Run: php benchmarks/perf-l2-guard.php --record\n");
    exit(2);
}

$baseline = json_decode((string)file_get_contents($baselinePath), true);
if (!is_array($baseline)) {
    fwrite(STDERR, "Invalid baseline JSON: {$baselinePath}\n");
    exit(3);
}

$failures = compareSuite(
    $baseline['bench'] ?? [],
    $current['bench'] ?? [],
    $maxIncreasePct,
    $maxCpuIncreasePct,
    $maxMemIncreasePct,
    $maxMemKb,
    $labelsOnly,
    $labelsIgnore
);

if ($failures !== []) {
    foreach ($failures as $line) {
        fwrite(STDERR, $line . "\n");
    }
    exit(1);
}

echo "L2 perf guard OK\n";
exit(0);

function runBench(string $php, string $script): array
{
    $cmd = 'XDEBUG_MODE=off ' . escapeshellarg($php) . ' -d xdebug.mode=off ' . escapeshellarg($script);
    $descriptors = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($process)) {
        return ['exit' => 1, 'stdout' => '', 'stderr' => 'Failed to start process'];
    }

    $stdout = stream_get_contents($pipes[1]) ?: '';
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[2]);
    $exit = proc_close($process);

    $parsed = parseBenchOutput($stdout);

    return [
        'exit' => $exit,
        'stdout' => $stdout,
        'stderr' => $stderr,
        'benchDb' => $parsed['benchDb'],
        'env' => $parsed['env'],
        'rows' => $parsed['rows'],
    ];
}

function parseBenchOutput(string $output): array
{
    $rows = [];
    $benchDb = null;
    $env = null;
    $lastLabel = null;

    foreach (preg_split('/\r?\n/', trim($output)) as $line) {
        if (preg_match('/^Env:\s*(.+)$/', $line, $m)) {
            $env = parseEnvLine($m[1]);
            continue;
        }
        if (preg_match('/^Bench DB:\s*(.+)$/', $line, $m)) {
            $benchDb = trim($m[1]);
            continue;
        }
        if (preg_match('/^([a-zA-Z0-9_-]+)\s+skipped$/', $line, $m)) {
            $lastLabel = $m[1];
            $rows[$lastLabel] = [
                'skipped' => true,
            ];
            continue;
        }
        if (!preg_match('/^([a-zA-Z0-9_-]+)\s+total=\s*([\d.]+)\s*ms\s+per=\s*([\d.]+)\s*ms\s+peak=\s*([-\d]+)\s*KB(?:\s+cpu=\s*([\d.]+)\s*ms)?$/', $line, $m)) {
            if ($lastLabel !== null && preg_match('/^\s*stats:\s*(.+)$/', $line, $statsMatch)) {
                $rows[$lastLabel]['stats'] = parseStatsLine($statsMatch[1]);
            }
            continue;
        }
        $lastLabel = $m[1];
        $rows[$lastLabel] = [
            'totalMs' => (float)$m[2],
            'perMs' => (float)$m[3],
            'peakKb' => (int)$m[4],
            'cpuMs' => isset($m[5]) ? (float)$m[5] : null,
        ];
    }

    return ['benchDb' => $benchDb, 'env' => $env, 'rows' => $rows];
}

function parseStatsLine(string $line): array
{
    $line = trim($line);
    if ($line === '') {
        return [];
    }
    if ($line === 'backend-unavailable') {
        return ['backendUnavailable' => 1];
    }

    $stats = [];
    foreach (preg_split('/\s+/', $line) as $part) {
        $pos = strpos($part, '=');
        if ($pos === false) {
            continue;
        }

        $key = substr($part, 0, $pos);
        $value = substr($part, $pos + 1);
        if ($key === '') {
            continue;
        }

        $stats[$key] = is_numeric($value) ? (int)$value : $value;
    }

    return $stats;
}

function parseEnvLine(string $line): array
{
    $out = [];
    foreach (preg_split('/\s+/', trim($line)) as $part) {
        if ($part === '') {
            continue;
        }
        $pos = strpos($part, '=');
        if ($pos === false) {
            continue;
        }
        $out[substr($part, 0, $pos)] = substr($part, $pos + 1);
    }
    return $out;
}

function compareSuite(
    array $baseline,
    array $current,
    float $defaultIncreasePct,
    float $defaultCpuIncreasePct,
    float $defaultMemIncreasePct,
    float $maxMemKb,
    array $only,
    array $ignore
): array {
    $failures = [];
    $labels = array_keys($baseline);
    sort($labels);

    foreach ($labels as $label) {
        if ($only !== [] && !in_array($label, $only, true)) {
            continue;
        }
        if (in_array($label, $ignore, true)) {
            continue;
        }
        if (!isset($current[$label])) {
            $failures[] = "Missing benchmark label: {$label}";
            continue;
        }

        $base = $baseline[$label];
        $now = $current[$label];

        $failures = array_merge($failures, compareMetric($label, 'perMs', $base, $now, $defaultIncreasePct));
        $failures = array_merge($failures, compareMetric($label, 'cpuMs', $base, $now, $defaultCpuIncreasePct));
        $failures = array_merge($failures, compareMemory($label, $base, $now, $defaultMemIncreasePct, $maxMemKb));
    }

    return $failures;
}

function smokeCheckSuite(array $rows, array $requestedBackends): array
{
    $failures = [];

    $hotDbStats = rowStats($rows, 'hot-db', $failures);
    $collectionDbStats = rowStats($rows, 'collection-db', $failures);

    if (($hotDbStats['selects'] ?? 0) <= 0) {
        $failures[] = 'hot-db: expected DB selects > 0';
    }
    $collectionDbSelects = (int)($collectionDbStats['selects'] ?? 0);
    if ($collectionDbSelects <= 0) {
        $failures[] = 'collection-db: expected DB selects > 0';
    }

    foreach ($requestedBackends as $backend) {
        $hotLabel = 'hot-' . $backend;
        $mixedLabel = 'mixed-' . $backend;
        $collectionLabel = 'collection-' . $backend;

        $hotStats = rowStats($rows, $hotLabel, $failures);
        $mixedStats = rowStats($rows, $mixedLabel, $failures);
        $collectionStats = rowStats($rows, $collectionLabel, $failures);

        if ($hotStats !== [] && ($hotStats['selects'] ?? -1) !== 0) {
            $failures[] = "{$hotLabel}: expected selects=0 on hot L2 hit path";
        }
        if ($hotStats !== [] && ($hotStats['hits'] ?? 0) <= 0) {
            $failures[] = "{$hotLabel}: expected cache hits > 0";
        }

        if ($mixedStats !== [] && ($mixedStats['updates'] ?? 0) <= 0) {
            $failures[] = "{$mixedLabel}: expected updates > 0 on mixed churn lane";
        }
        if ($mixedStats !== [] && ($mixedStats['puts'] ?? 0) <= 0) {
            $failures[] = "{$mixedLabel}: expected cache puts > 0 on mixed churn lane";
        }

        if ($collectionStats !== [] && ($collectionStats['hits'] ?? 0) <= 0) {
            $failures[] = "{$collectionLabel}: expected collection cache hits > 0";
        }
        if ($collectionStats !== [] && ($collectionStats['misses'] ?? -1) !== 0) {
            $failures[] = "{$collectionLabel}: expected misses=0 in measured collection hot path";
        }
    }

    return $failures;
}

function rowStats(array $rows, string $label, array &$failures): array
{
    $row = $rows[$label] ?? null;
    if (!is_array($row)) {
        $failures[] = "Missing benchmark label: {$label}";
        return [];
    }
    if (($row['skipped'] ?? false) === true || (($row['stats']['backendUnavailable'] ?? 0) === 1)) {
        $failures[] = "{$label}: backend unavailable";
        return [];
    }

    $stats = $row['stats'] ?? null;
    if (!is_array($stats)) {
        $failures[] = "{$label}: missing stats line";
        return [];
    }

    return $stats;
}

function compareMetric(string $label, string $metric, array $base, array $now, float $allowedPct): array
{
    $baseline = $base[$metric] ?? null;
    $current = $now[$metric] ?? null;
    if (!is_int($baseline) && !is_float($baseline)) {
        return [];
    }
    if (!is_int($current) && !is_float($current)) {
        return ["{$label}: missing {$metric}"];
    }
    if ($baseline <= 0.0) {
        return [];
    }

    $pct = (($current - $baseline) / $baseline) * 100.0;
    if ($pct <= $allowedPct) {
        return [];
    }

    return [
        sprintf(
            '%s: %s regression %.2f%% exceeds allowed %.2f%% (baseline=%.4f current=%.4f)',
            $label,
            $metric,
            $pct,
            $allowedPct,
            $baseline,
            $current
        ),
    ];
}

function compareMemory(string $label, array $base, array $now, float $allowedPct, float $maxMemKb): array
{
    $baseline = $base['peakKb'] ?? null;
    $current = $now['peakKb'] ?? null;
    if (!is_int($baseline) || !is_int($current)) {
        return [];
    }
    if ($baseline <= 0) {
        if ($maxMemKb >= 0 && $current > $maxMemKb) {
            return [
                sprintf(
                    '%s: peakKb=%d exceeds absolute cap %.0f KB',
                    $label,
                    $current,
                    $maxMemKb
                ),
            ];
        }
        return [];
    }

    $pct = (($current - $baseline) / $baseline) * 100.0;
    if ($pct <= $allowedPct) {
        return [];
    }

    return [
        sprintf(
            '%s: peakKb regression %.2f%% exceeds allowed %.2f%% (baseline=%d current=%d)',
            $label,
            $pct,
            $allowedPct,
            $baseline,
            $current
        ),
    ];
}

function envBool(string $name, bool $default): bool
{
    $raw = getenv($name);
    if ($raw === false || $raw === '') {
        return $default;
    }

    $value = strtolower(trim((string)$raw));
    if (in_array($value, ['0', 'false', 'off', 'no'], true)) {
        return false;
    }
    if (in_array($value, ['1', 'true', 'on', 'yes'], true)) {
        return true;
    }

    return $default;
}

function envFloat(string $name, float $default): float
{
    $raw = getenv($name);
    if ($raw === false || trim((string)$raw) === '') {
        return $default;
    }
    return (float)$raw;
}

function envList(string $name): array
{
    $raw = getenv($name);
    if ($raw === false || trim((string)$raw) === '') {
        return [];
    }

    $out = [];
    foreach (explode(',', (string)$raw) as $part) {
        $value = trim($part);
        if ($value !== '') {
            $out[] = $value;
        }
    }

    return array_values(array_unique($out));
}

function envListDefault(string $name, array $default): array
{
    $value = envList($name);
    return $value === [] ? $default : $value;
}
