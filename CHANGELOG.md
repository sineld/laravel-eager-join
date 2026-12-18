# Changelog

## 1.0.1 - 2026-12-18

Thanks to @1YalcinSahin1 for finding and fixing these.


- `withWhereHas()` no longer inner joins when the query has an `or` condition or a later `with()` changes the
  relation's eager load: parents without a matching related row were left out.
- Models whose table has no column for their key (default `id`), or that have no primary key (`$primaryKey = null`),
  no longer fail with an SQL error or a `TypeError`.
- The schema cache key includes the database name, so a connection pointed at another database (multi-tenancy) does
  not reuse another database's column lists.
- With `schema_cache.store` set, queue and Octane workers read the schema again when another process (a deploy running
  `migrate`) has flushed the store: one cache read per job or request. Without a store, nothing changes.
- The README and config describe how inferred inner joins treat orphaned rows.

## 1.0.0 - 2026-12-18

First release.

- Eager loads run as one SQL query with a join per relation: every relationship type in the Laravel documentation,
  nested and constrained eager loads, pivots, morphs, one-of-many, through relations, `withWhereHas`, pagination.
- Results identical to stock Eloquent, tested against it on SQLite, MySQL and PostgreSQL with Laravel 12 and 13.
- Global or per-model activation; per-query and per-model join types (`inner`, `left`) and opt-outs.
- `connections`, `strict` mode, the `RelationNotJoined` event and fallback logging.
- `eager-join:doctor`, `eager-join:explain` and `eager-join:cache` commands.
- Benchmarks on three databases, on the same machine and over a simulated network.
