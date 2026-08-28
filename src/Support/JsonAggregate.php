<?php

namespace KeyAgency\KaiPersonalize\Support;

use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * SQL expressions for reading a JSON key as a number.
 *
 * Laravel's `->` operator only works in where clauses; there is no builder API
 * for SUM/MAX/AVG over a JSON key, so we build that expression ourselves. Only
 * the driver-specific function names live here — the arithmetic does not.
 */
class JsonAggregate
{
    /**
     * Reads $key from $column as a number. Yields NULL when the key is absent
     * or JSON null, so SUM/MAX/AVG skip it — the same way `?? 0` makes it drop
     * out in PHP.
     *
     * DECIMAL rather than UNSIGNED on purpose: casting to UNSIGNED rounds,
     * while PHP's intval() truncates, which would shift scores by one.
     *
     * $column and $key are always literals from our own code, never input, but
     * they end up unescaped in selectRaw — hence the guard.
     */
    public static function number(ConnectionInterface $connection, string $column, string $key): string
    {
        foreach ([$column, $key] as $segment) {
            if (! preg_match('/^[A-Za-z0-9_]+$/', $segment)) {
                throw new InvalidArgumentException("Unsafe JSON path segment: {$segment}");
            }
        }

        return match ($connection->getDriverName()) {
            'sqlite' => "CAST(json_extract({$column}, '$.{$key}') AS REAL)",
            'pgsql' => "NULLIF({$column}->>'{$key}', '')::numeric",
            'sqlsrv' => "CAST(JSON_VALUE({$column}, '$.{$key}') AS DECIMAL(20,4))",
            // MySQL / MariaDB. NULLIF catches JSON null: JSON_UNQUOTE returns
            // the string 'null' there, which would cast to 0 with a warning.
            default => "CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$key}')), 'null') AS DECIMAL(20,4))",
        };
    }
}
