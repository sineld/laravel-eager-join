<?php

namespace Sineld\EagerJoin\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;

/**
 * Column lists and foreign keys of tables, read once per process (and per cache TTL when a store is set).
 */
final class SchemaCache
{
    /** @var array<string, array{columns: array<string, bool>, types: array<string, string>, foreign_keys: array<int, array<int, mixed>>}> */
    private static array $tables = [];

    /** The configured store's version this process read its schema at, null before the first read. */
    private static ?int $version = null;

    /**
     * @return array<int, string>
     */
    public static function columns(Connection $connection, string $table): array
    {
        return array_keys(self::table($connection, $table)['columns']);
    }

    public static function type(Connection $connection, string $table, string $column): ?string
    {
        return self::table($connection, $table)['types'][$column] ?? null;
    }

    /**
     * Whether the column is NOT NULL and has a foreign key constraint on the given column.
     */
    public static function isRequiredForeignKey(Connection $connection, string $table, string $column, string $foreignTable, string $foreignColumn): bool
    {
        $info = self::table($connection, $table);

        if (($info['columns'][$column] ?? true) !== false) {
            return false;
        }

        foreach ([$foreignTable, $connection->getTablePrefix().$foreignTable] as $candidate) {
            if (in_array([[$column], $candidate, [$foreignColumn]], $info['foreign_keys'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{columns: array<string, bool>, types: array<string, string>, foreign_keys: array<int, array<int, mixed>>}
     */
    public static function table(Connection $connection, string $table): array
    {
        // The database name is part of the key: a connection may be pointed at another database (multi-tenancy).
        $key = $connection->getName().'.'.$connection->getDatabaseName().'.'.$table;

        return self::$tables[$key] ??= self::remember($key, function () use ($connection, $table) {
            $schema = $connection->getSchemaBuilder();

            return [
                'columns' => array_column($columns = $schema->getColumns($table), 'nullable', 'name'),
                'types' => array_column($columns, 'type_name', 'name'),
                'foreign_keys' => array_map(
                    fn (array $key) => [$key['columns'], $key['foreign_table'], $key['foreign_columns']],
                    $schema->getForeignKeys($table),
                ),
            ];
        });
    }

    public static function flush(): void
    {
        self::forgetLocal();

        if ($store = config('eager-join.schema_cache.store')) {
            Cache::store($store)->increment('eager-join:version');
        }
    }

    /**
     * Forget what this process read when another process (a deploy running migrate) has flushed the configured
     * cache store since, so a long running queue worker or Octane worker sees the new schema without a restart.
     * One cache read; nothing without a configured store, where only a restart refreshes the schema.
     */
    public static function refreshIfStale(): void
    {
        if (self::$version === null || ! $store = config('eager-join.schema_cache.store')) {
            return;
        }

        if ((int) Cache::store($store)->get('eager-join:version', 0) !== self::$version) {
            self::forgetLocal();
        }
    }

    /**
     * Forget what this process read. The configured cache store, if any, is kept.
     */
    public static function forgetLocal(): void
    {
        self::$tables = [];
        self::$version = null;
    }

    private static function remember(string $key, Closure $callback): array
    {
        if (! $store = config('eager-join.schema_cache.store')) {
            return $callback();
        }

        $cache = Cache::store($store);
        self::$version ??= (int) $cache->get('eager-join:version', 0);

        return $cache->remember(
            'eager-join:'.self::$version.':'.$key,
            (int) config('eager-join.schema_cache.ttl', 86400),
            $callback,
        );
    }
}
