<?php
declare(strict_types=1);

namespace Archetype\Schema;

/** @phpstan-type Compatibility array{breaking:list<array<string,mixed>>,warnings:list<array<string,mixed>>} */
final class SchemaCompatibilityChecker
{
    /**
     * @param array<int,array<string,mixed>> $details
     * @return Compatibility
     */
    public function analyze(array $details): array
    {
        $breaking = [];
        $warnings = [];

        foreach ($details as $detail) {
            $op = (string)($detail['op'] ?? '');
            if ($op === '') {
                continue;
            }

            if ($op === 'drop_table') {
                $table = (string)($detail['table'] ?? '');
                $breaking[] = $this->breaking('drop_table', "Table dropped: {$table}", $detail);
                continue;
            }

            if ($op === 'drop_column') {
                $table = (string)($detail['table'] ?? '');
                $column = (string)($detail['column'] ?? '');
                $breaking[] = $this->breaking('drop_column', "Column dropped: {$table}.{$column}", $detail);
                continue;
            }

            if ($op === 'alter_column') {
                $field = (string)($detail['field'] ?? '');
                $table = (string)($detail['table'] ?? '');
                $column = (string)($detail['column'] ?? '');
                if ($field === 'type') {
                    $from = (string)($detail['from'] ?? '');
                    $to = (string)($detail['to'] ?? '');
                    $breaking[] = $this->breaking(
                        'alter_column_type',
                        "Column type changed: {$table}.{$column} {$from} -> {$to}",
                        $detail
                    );
                    continue;
                }
                if ($field === 'nullable') {
                    $from = (bool)($detail['from'] ?? false);
                    $to = (bool)($detail['to'] ?? false);
                    if ($from === true && $to === false) {
                        $breaking[] = $this->breaking(
                            'tighten_nullability',
                            "Column nullability tightened: {$table}.{$column} NULL -> NOT NULL",
                            $detail
                        );
                    } else {
                        $warnings[] = $this->warning(
                            'alter_column_nullable',
                            "Column nullability changed: {$table}.{$column}",
                            $detail
                        );
                    }
                    continue;
                }
            }
        }

        return ['breaking' => $breaking, 'warnings' => $warnings];
    }

    /**
     * @param array<string,mixed> $detail
     * @return array<string,mixed>
     */
    private function breaking(string $rule, string $message, array $detail): array
    {
        return [
            'level' => 'breaking',
            'rule' => $rule,
            'message' => $message,
            'detail' => $detail,
        ];
    }

    /**
     * @param array<string,mixed> $detail
     * @return array<string,mixed>
     */
    private function warning(string $rule, string $message, array $detail): array
    {
        return [
            'level' => 'warning',
            'rule' => $rule,
            'message' => $message,
            'detail' => $detail,
        ];
    }
}

