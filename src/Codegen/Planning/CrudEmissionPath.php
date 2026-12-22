<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\StatementIr;

/** @internal Diagnostic labels for the selected inputs. They do not drive code generation. */
enum CrudEmissionPath: string
{
    case INSERT_CURRENT = 'insert_current';

    case UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE = 'update_snapshot_dual_fallback_where';
    case UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP = 'update_snapshot_dual_fallback_lookup';
    case UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED = 'update_snapshot_dual_fallback_guarded';
    case UPDATE_WHERE_DUAL = 'update_where_dual';
    case UPDATE_LOOKUP_DUAL = 'update_lookup_dual';
    case UPDATE_GUARDED_CURRENT = 'update_guarded_current';

    case DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE = 'delete_snapshot_dual_fallback_where';
    case DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP = 'delete_snapshot_dual_fallback_lookup';
    case DELETE_SNAPSHOT_DUAL_FALLBACK_CURRENT = 'delete_snapshot_dual_fallback_current';
    case DELETE_WHERE_DUAL = 'delete_where_dual';
    case DELETE_LOOKUP_DUAL = 'delete_lookup_dual';
    case DELETE_CURRENT_ONLY = 'delete_current_only';
    case DELETE_WHERE_ONLY = 'delete_where_only';
    case DELETE_LOOKUP_ONLY = 'delete_lookup_only';
    case DELETE_SNAPSHOT_FALLBACK_LOOKUP = 'delete_snapshot_fallback_lookup';

    public static function describe(
        string $kind,
        ?StatementKeyPlan $current,
        bool $snapshot,
        ?StatementKeyPlan $recovery,
    ): self {
        $lookup = $recovery?->lookup !== null;
        $where = $recovery !== null && !$lookup;
        if ($kind === StatementIr::KIND_INSERT) {
            return self::INSERT_CURRENT;
        }
        if ($kind === StatementIr::KIND_UPDATE) {
            return match (true) {
                $where => $snapshot ? self::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE : self::UPDATE_WHERE_DUAL,
                $lookup => $snapshot ? self::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP : self::UPDATE_LOOKUP_DUAL,
                default => $snapshot ? self::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED : self::UPDATE_GUARDED_CURRENT,
            };
        }
        if ($current === null) {
            return $where ? self::DELETE_WHERE_ONLY
                : ($snapshot ? self::DELETE_SNAPSHOT_FALLBACK_LOOKUP : self::DELETE_LOOKUP_ONLY);
        }
        return match (true) {
            $where => $snapshot ? self::DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE : self::DELETE_WHERE_DUAL,
            $lookup => $snapshot ? self::DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP : self::DELETE_LOOKUP_DUAL,
            default => $snapshot ? self::DELETE_SNAPSHOT_DUAL_FALLBACK_CURRENT : self::DELETE_CURRENT_ONLY,
        };
    }
}
