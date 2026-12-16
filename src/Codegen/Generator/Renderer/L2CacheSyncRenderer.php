<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

final class L2CacheSyncRenderer
{
    /**
     * @param string[] $setup
     * @param string[] $action
     * @param string[] $captureVars
     * @return string[]
     */
    public function renderSyncAction(
        array $setup,
        array $action,
        array $captureVars,
        ?string $writeClient
    ): array {
        if ($writeClient === null || $writeClient === '') {
            return array_merge($setup, $action);
        }

        $clientExpr = var_export($writeClient, true);
        $closureSignature = 'function ()';
        if ($captureVars !== []) {
            $closureSignature .= ' use (' . implode(', ', $captureVars) . ')';
        }
        $closureSignature .= ': void {';

        $lines = $setup;
        $lines[] = "\$__cacheTx = \$this->dataAccess->transactionExecutor({$clientExpr});";
        $lines[] = 'if ($__cacheTx instanceof \Archetype\Database\TransactionHookExecutor && $__cacheTx->getLevel() > 0) {';
        $lines[] = "    \$__cacheTx->addAfterCommitCallback({$closureSignature}";
        foreach ($action as $line) {
            $lines[] = '        ' . $line;
        }
        $lines[] = '    }, synchronize: true);';
        $lines[] = '} else {';
        foreach ($action as $line) {
            $lines[] = '    ' . $line;
        }
        $lines[] = '}';

        return $lines;
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    public function renderCollectionCacheKeyEvictAction(
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        $pad = str_repeat(' ', $indent);
        $hasNullVar = '$__colCacheHasNull' . $counter;
        $paramsVar = '$__colCacheParams' . $counter;
        $keyVar = '$__colCacheKey' . $counter;
        $lines = [];
        $lines[] = "{$pad}{$hasNullVar} = false;";
        $lines[] = "{$pad}{$paramsVar} = [];";
        foreach ($paramOrder as $paramName) {
            $argVar = $argVars[$paramName];
            $paramNameLiteral = var_export($paramName, true);
            $lines[] = "{$pad}if ({$argVar} === null) {";
            $lines[] = "{$pad}    {$hasNullVar} = true;";
            $lines[] = "{$pad}}";
            $lines[] = "{$pad}{$paramsVar}[{$paramNameLiteral}] = {$argVar};";
        }
        $lines[] = "{$pad}if (!{$hasNullVar}) {";
        $lines[] = "{$pad}    {$keyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$paramsVar});";
        $lines[] = "{$pad}    \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$keyVar});";
        $lines[] = "{$pad}}";

        return $lines;
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $newArgVars
     * @param array<string, string> $oldArgVars
     * @return string[]
     */
    public function renderCollectionCacheDualKeyEvictAction(
        string $relationIdLiteral,
        array $paramOrder,
        array $newArgVars,
        array $oldArgVars,
        int $counter,
        int $indent = 0
    ): array {
        $pad = str_repeat(' ', $indent);
        $newHasNullVar = '$__colCacheHasNull' . $counter;
        $newParamsVar = '$__colCacheParams' . $counter;
        $newKeyVar = '$__colCacheKey' . $counter;
        $oldHasNullVar = '$__colCacheOldHasNull' . $counter;
        $oldParamsVar = '$__colCacheOldParams' . $counter;
        $oldKeyVar = '$__colCacheOldKey' . $counter;
        $lines = [];

        $lines[] = "{$pad}{$newKeyVar} = null;";
        $lines[] = "{$pad}{$oldKeyVar} = null;";
        $lines[] = "{$pad}{$newHasNullVar} = false;";
        $lines[] = "{$pad}{$newParamsVar} = [];";
        $lines[] = "{$pad}{$oldHasNullVar} = false;";
        $lines[] = "{$pad}{$oldParamsVar} = [];";

        foreach ($paramOrder as $paramName) {
            $newArgVar = $newArgVars[$paramName];
            $oldArgVar = $oldArgVars[$paramName];
            $paramNameLiteral = var_export($paramName, true);

            $lines[] = "{$pad}if ({$newArgVar} === null) {";
            $lines[] = "{$pad}    {$newHasNullVar} = true;";
            $lines[] = "{$pad}}";
            $lines[] = "{$pad}{$newParamsVar}[{$paramNameLiteral}] = {$newArgVar};";

            $lines[] = "{$pad}if ({$oldArgVar} === null) {";
            $lines[] = "{$pad}    {$oldHasNullVar} = true;";
            $lines[] = "{$pad}}";
            $lines[] = "{$pad}{$oldParamsVar}[{$paramNameLiteral}] = {$oldArgVar};";
        }

        $lines[] = "{$pad}if (!{$newHasNullVar}) {";
        $lines[] = "{$pad}    {$newKeyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$newParamsVar});";
        $lines[] = "{$pad}    \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$newKeyVar});";
        $lines[] = "{$pad}}";
        $lines[] = "{$pad}if (!{$oldHasNullVar}) {";
        $lines[] = "{$pad}    {$oldKeyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$oldParamsVar});";
        $lines[] = "{$pad}    if ({$oldKeyVar} !== {$newKeyVar}) {";
        $lines[] = "{$pad}        \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$oldKeyVar});";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}}";

        return $lines;
    }
}
