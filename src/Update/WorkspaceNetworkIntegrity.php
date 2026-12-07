<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

/**
 * Independent network database verification: visible table/column metadata
 * exact cardinality and native serialized row hashes of ordinary tables.
 * Not a complete comparison of all database objects, types or privileges.
 */
final class WorkspaceNetworkIntegrity
{
    /** @param callable(string):string $query
     *  @param callable(string,callable(string):void):void $stream
     *  @return array{catalog_sha256:string,rows_sha256:string,data_sha256:string}
     */
    public static function fingerprint(string $driver, callable $query, callable $stream): array
    {
        try {
            if (!in_array($driver, ['postgresql', 'mysql', 'mariadb'], true)) {
                throw new \RuntimeException();
            }
            $postgres = $driver === 'postgresql';
            $scope = $postgres
                ? "table_schema NOT IN ('pg_catalog','information_schema') AND table_schema NOT LIKE 'pg_toast%' AND table_schema NOT LIKE 'pg_temp_%'"
                : 'table_schema = DATABASE()';
            $json = $postgres ? 'json_build_array' : 'JSON_ARRAY';
            $cast = $postgres ? '::text' : '';
            $tables = self::records($query("SELECT $json(table_schema,table_name,table_type)$cast FROM information_schema.tables WHERE $scope"), 3);
            $columnFields = 'table_schema,table_name,column_name,ordinal_position,data_type,is_nullable,column_default,character_maximum_length,numeric_precision,numeric_scale,datetime_precision,collation_name';
            $columnFields .= $postgres ? ',udt_schema,udt_name,is_identity,identity_generation,is_generated,generation_expression'
                : ',column_type,extra,generation_expression,character_set_name';
            $columns = self::records($query("SELECT $json($columnFields)$cast FROM information_schema.columns WHERE $scope"), $postgres ? 18 : 16);

            $rows = [];
            $data = [];
            foreach ($tables as [$schema, $table, $type]) {
                // Metadata includes views, but reading views could execute
                // application functions or access unrelated databases.
                if ($type !== 'BASE TABLE') {
                    continue;
                }
                if (!is_string($schema) || !is_string($table)) {
                    throw new \RuntimeException();
                }
                $qualified = self::identifier($schema, $postgres).'.'.self::identifier($table, $postgres);
                $count = trim($query('SELECT COUNT(*) FROM '.$qualified));
                if (!preg_match('/^(?:0|[1-9][0-9]*)$/D', $count)) {
                    throw new \RuntimeException();
                }
                $rows[] = [$schema, $table, $count];
                $tableColumns = array_values(array_filter($columns, static fn (array $column): bool => $column[0] === $schema && $column[1] === $table));
                usort($tableColumns, static fn (array $a, array $b): int => (int) $a[3] <=> (int) $b[3]);
                if ($postgres) {
                    // row_to_json preserves JSON text and column order (unlike
                    // jsonb canonicalization). Hash within the server.
                    $statement = "SELECT digest FROM (SELECT encode(sha256(convert_to(row_to_json(t)::text, 'UTF8')), 'hex') AS digest FROM ".$qualified.' AS t) AS hashes ORDER BY digest COLLATE "C"';
                } else {
                    $fields = [];
                    foreach ($tableColumns as $column) {
                        if (!is_string($column[2])) {
                            throw new \RuntimeException();
                        }
                        $field = self::identifier($column[2], false);
                        // NULL has its own tag; HEX frames binary strings,
                        // embedded delimiters and empty values unambiguously.
                        $fields[] = "IF($field IS NULL,'N',CONCAT('V',HEX(CAST($field AS BINARY))))";
                    }
                    if ($fields === []) {
                        throw new \RuntimeException();
                    }
                    $statement = "SELECT SHA2(CONCAT(".implode(",'|',", $fields)."),256) AS digest FROM ".$qualified.' ORDER BY BINARY digest';
                }
                $data[] = [$schema, $table, self::streamDigest($statement, $count, $stream)];
            }
            return [
                'catalog_sha256' => self::digest([$tables, $columns]),
                'rows_sha256' => self::digest($rows),
                'data_sha256' => self::digest($data),
            ];
        } catch (\Throwable) {
            // Metadata and client errors may contain private schema details.
            throw WorkspaceDatabaseEnvironment::error('network_integrity_failed');
        }
    }

    /** Stream sorted, fixed-width hexadecimal hashes; preserve multiplicity. */
    private static function streamDigest(string $statement, string $count, callable $stream): string
    {
        $hash = hash_init('sha256');
        $pending = '';
        $previous = null;
        $seen = 0;
        $consume = static function (string $chunk) use (&$pending, &$previous, &$seen, $hash): void {
            $pending .= $chunk;
            while (($end = strpos($pending, "\n")) !== false) {
                $line = rtrim(substr($pending, 0, $end), "\r");
                $pending = substr($pending, $end + 1);
                if (!preg_match('/^[a-f0-9]{64}$/D', $line) || ($previous !== null && strcmp($previous, $line) > 0)) {
                    throw new \RuntimeException();
                }
                hash_update($hash, $line."\n");
                $previous = $line;
                ++$seen;
            }
            if (strlen($pending) > 65) {
                throw new \RuntimeException();
            }
        };
        $stream($statement, $consume);
        if ($pending !== '' || (string) $seen !== $count) {
            throw new \RuntimeException();
        }
        return hash_final($hash);
    }

    /** @return list<array> */
    private static function records(string $output, int $width): array
    {
        $records = [];
        foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
            if ($line === '' && trim($output) === '') {
                continue;
            }
            $record = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($record) || !array_is_list($record) || count($record) !== $width) {
                throw new \RuntimeException();
            }
            foreach ($record as $value) {
                if ($value !== null && !is_string($value) && !is_int($value)) {
                    throw new \RuntimeException();
                }
            }
            $records[] = $record;
        }
        // Client/server collations must not determine the digest ordering.
        usort($records, static fn (array $a, array $b): int => strcmp(
            json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
        return $records;
    }

    private static function identifier(string $value, bool $postgres): string
    {
        if ($value === '' || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new \RuntimeException();
        }
        $quote = $postgres ? '"' : chr(96);
        return $quote.str_replace($quote, $quote.$quote, $value).$quote;
    }

    private static function digest(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public static function assertMatches(array $expected, array $actual): void
    {
        if (!isset($expected['catalog_sha256'], $expected['rows_sha256'], $expected['data_sha256']) || $expected !== $actual) {
            throw WorkspaceDatabaseEnvironment::error('network_integrity_mismatch');
        }
    }
}
