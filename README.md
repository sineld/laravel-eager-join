# Laravel Eager Join

[![Tests](https://github.com/sineld/laravel-eager-join/actions/workflows/tests.yml/badge.svg)](https://github.com/sineld/laravel-eager-join/actions/workflows/tests.yml)

Runs Eloquent eager loading as one SQL query. With the package enabled,

```php
Classroom::with('students')->get();
```

runs one query instead of two:

```sql
select "classrooms".*, "ej1"."__ej1_0", "ej1"."__ej1_1", ...
from "classrooms"
left join (select "students"."id" as "__ej1_0", "students"."name" as "__ej1_1", ... from "students") as "ej1"
    on "ej1"."__ej1_2" = "classrooms"."id"
order by "classrooms"."id" asc, "ej1"."__ej1_0" asc
```

and returns exactly the same models as stock Eloquent: the same attributes, casts, relations, pivots, order and
global scopes. Every usage in the [Laravel relationship documentation](https://laravel.com/docs/eloquent-relationships)
is covered and tested against stock Eloquent on SQLite, MySQL and PostgreSQL: see [Relations](docs/README.md).

Requires PHP 8.3+, Laravel 12 or 13, and SQLite 3.25+, MySQL 8.0.11+ or PostgreSQL 10+ (window functions).

## Installation

```bash
composer require sineld/laravel-eager-join
```

## Enabling

**For every model**, with no code change:

```dotenv
EAGER_JOIN_ENABLED=true
```

Every model that does not declare its own Eloquent builder now joins its eager loads.

**For some models**: set `EAGER_JOIN_MODE=opt-in` and use the trait:

```php
use Sineld\EagerJoin\Concerns\EagerLoadsWithJoins;

class Classroom extends Model
{
    use EagerLoadsWithJoins;
}
```

A model with its own builder adds the `Sineld\EagerJoin\Concerns\JoinsEagerLoads` trait to that builder.

**Per query and per model:**

```php
Classroom::with('students')->withoutJoins()->get();   // stock eager loading for this query
Classroom::with('students')->joinEager()->get();      // join even when disabled in config
Exam::with('student')->joinEager(['student' => 'inner'])->get();
Student::with('exams', 'courses')->joinEager(['courses' => false])->get(); // courses with a separate query

class AuditLog extends Model
{
    protected $eagerJoin = false;                     // never join this model's eager loads
}

class Student extends Model
{
    protected $eagerJoin = ['courses' => false, 'classroom' => 'inner']; // per relation path, by default
}
```

`joinEager([...])` on a query overrides the model's array for the paths it names. `connections` in the config
limits joining to the named connections.

`except_models` in the config does the same for models you cannot change.

## Join types

The join is chosen per relation so that the result never changes:

| Join | When |
|---|---|
| `LEFT JOIN` | the default: a parent may have no related row, and still has to come back |
| `INNER JOIN` | a belongs-to whose foreign key is `NOT NULL` with a foreign key constraint and no extra conditions, so every row has its parent; `withWhereHas()`, which only returns parents with a match; or when you ask with `joinEager(['relation' => 'inner'])` |

The inferred `INNER JOIN` trusts the foreign key constraint. Rows written while constraints were not enforced
(`FOREIGN_KEY_CHECKS=0` during an import, SQLite without `foreign_key_constraints`, tables whose engine does not
enforce them) can point to a missing parent: stock Eloquent returns such a row with a `null` relation, while the
inner join leaves the row out. Set `infer_inner_joins` to `false` if your data may contain such rows.

A relation under a `LEFT JOIN` is always `LEFT JOIN`ed too. `RIGHT`, `FULL` and `CROSS` joins are never needed:
eager loading starts from the parent rows and only adds to them. `php artisan eager-join:explain` shows the choice.

## Relations

All relation types are joined: has one, has many, belongs to, has one of many (`latestOfMany`, `oldestOfMany`,
`ofMany`, `one()`), has one/many through, belongs to many (pivot columns, custom pivot models, `wherePivot`,
`orderByPivot`), morph one, morph many, morph to many, morphed by many and morph to. Nested eager loads
(`with('classrooms.students.courses')`), constrained eager loads, `withTrashed()`, `withCount()` inside a relation,
`chaperone()`, `withDefault()`, eager limits (`->limit(2)` inside `with`), `$with` on the model, `first()` and
`paginate()` are all supported. [Relations](docs/README.md) has every usage with its SQL and benchmark.

**Morph to** relations need their possible types, since the parent rows are not read before the query:

```php
// config/eager-join.php
'morph_to' => [
    'types' => [
        Announcement::class => ['author' => [Teacher::class, Principal::class]],
    ],
],
```

Types named in `morphWith()`, `morphWithCount()` or `constrain()` are known without config. Rows of other types are
loaded with a separate query, as stock Eloquent does.

## When a relation is not joined

A relation the package cannot join exactly is loaded with stock Eloquent's separate query, and the rest of the query
is still joined. That happens when the relation:

- is a custom relation class, uses a custom query builder, or another database connection;
- has a `limit` or `offset` for all parents, `union`s, `groupBy`/`having`, a raw `orderByRaw`, selects an
  expression without an alias, or joins other tables while selecting `*`;
- is a to-many relation whose query does not select its model's key;
- is a second independent to-many branch (`with('students', 'teachers')`: rows would multiply), or is nested deeper
  than `to_many.max_depth`;
- is a morph to with unknown types.

The whole query is left to stock Eloquent when the parent query selects from a subquery, uses unions, locks its
rows (`lockForUpdate()`), joins other tables while selecting `*`, is `distinct` without its key, is ordered by a
select alias (`withCount(...)->orderBy('x_count')`) while it has to be wrapped, or does not select its key while a
to-many relation needs it.

Every fallback dispatches a `Sineld\EagerJoin\Events\RelationNotJoined` event (model, path, reason, and whether
configuration asked for it). Set `EAGER_JOIN_LOG_FALLBACKS=true` to log every case with its reason, and
`EAGER_JOIN_STRICT=true` (in tests or CI) to throw a `RelationNotJoinedException` for the ones configuration did not
ask for: `joinEager(false)` paths, disabled relation types, `to_many` limits and `parent_wrap => never` do not throw.
Or ask:

```bash
php artisan eager-join:explain "App\Models\Classroom" students teachers
```

```php
Classroom::with('students', 'teachers')->explainJoins();
// ['sql' => 'select ...', 'joins' => ['students' => 'left'], 'fallbacks' => ['teachers' => '...']]
```

`php artisan eager-join:doctor` lists which models join their eager loads, and `php artisan eager-join:cache`
caches the column lists and foreign keys the package reads (cleared on its own after `migrate`).

## Performance

The point is fewer queries: one query instead of one per relation, which saves a round trip to the database per
relation. The package also takes care not to cost CPU or memory in exchange: rows are streamed, repeated rows are
skipped without copying, and related queries are kept to their parents' rows. [Benchmarks](docs/benchmarks/README.md)
measures every usage 100 times on three databases, on the same machine and over a simulated network, and lists the
known costs: with the database on the same machine, planning the joined query costs about 0.2 ms, which a single
network round trip outweighs.

Index your foreign keys: a join on an unindexed column reads the whole related table.

### When it helps

The gain is the round trips it saves, so it depends on how far the database is:

- **Database on another machine** (a managed database, a separate server or VM): this is where it pays. Each relation
  joined is one round trip less; in the benchmarks with 1 ms of latency, 26 to 37 of 38 usages are faster, the
  median by 7% (1,000 parents) to 36% (10 parents).
- **Database on the same machine** (SQLite, or MySQL or PostgreSQL on the application server): a round trip costs
  0.1 to 0.3 ms, and planning the joined query costs about as much. Expect no measurable gain; leave the package
  off, or enable it only for the connections that go over a network (`connections`).
- **Large results** (a thousand parents and more): the time goes into building models, which the package does not
  change. Keep exports and reports on separate queries with `->withoutJoins()`.

It was also tried on a real application: a Laravel 13 practice management app on PostgreSQL, with its production
pages (chosen from a week of its traces) replayed 30 times each against a copy of its data. All seven pages rendered
byte for byte the same HTML with the package on and off, and ran 1 to 14 fewer queries each:

| Page | Queries | Same machine | 1 ms latency |
|---|---|---:|---:|
| Message list | 30 → 21 | −6% | −19% |
| Message | 31 → 21 | −5% | −17% |
| Case list | 33 → 24 | +1% | −12% |
| Case (61 queries) | 61 → 47 | +2% | −9% |
| Contact list | 20 → 18 | +10% | −1% |
| Contact | 30 → 28 | +12% | +1% |
| Dashboard | 20 → 19 | +5% | 0% |

Two runs of the same code differ by up to 10% per page, so the same-machine column is noise: that application, whose
database runs on the application server, gains nothing from the package today. Behind 1 ms of latency, pages that
eager load lists gain 9 to 19%; pages whose queries are mostly counts and single lookups gain nothing either way.

## Configuration

```bash
php artisan vendor:publish --tag=eager-join-config
```

| Key | Default | |
|---|---|---|
| `enabled` | `false` (`EAGER_JOIN_ENABLED`) | master switch |
| `mode` | `global` (`EAGER_JOIN_MODE`) | `global` or `opt-in` |
| `relations.*` | `true` | turn joining off per relation type |
| `infer_inner_joins` | `true` | `INNER JOIN` required belongs-to relations |
| `to_many.max_per_query` | `1` | independent to-many branches joined in one query |
| `to_many.max_depth` | `3` | deepest nested relation joined |
| `parent_wrap` | `auto` | wrap the parent query in a derived table: `auto`, `always`, `never` |
| `morph_to.types` | `[]` | possible types of morph to relations |
| `schema_cache.store` | `null` | cache store for the schema the package reads (per process when null) |
| `except_models` | `[]` | models never joined |
| `connections` | `null` | connection names that may join; `null` for all |
| `strict` | `false` (`EAGER_JOIN_STRICT`) | throw when a relation falls back unasked |
| `log_fallbacks` | `false` | log relations loaded with a separate query |

## Known limitations

- Two pivot rows with the same keys and the same pivot values come back as one pivot (stock Eloquent returns both).
- The schema the package reads (columns, foreign keys) is kept per process: restart long-running workers (Octane,
  queues) after a migration, as you do for a deploy.
- A required belongs-to is `INNER JOIN`ed because its foreign key constraint guarantees the parent. If rows were
  written with foreign key checks off, set `infer_inner_joins` to `false`.
- The constraint closure of a relation that is not joined runs twice: once while planning, once for its query.
- On PostgreSQL, the types of one morph to must share a key column type: joining integer and UUID keys in one
  query fails. Leave such types out of `morph_to.types`, and they are loaded separately.
- On SQLite, a many-to-many nested under a to-many (`School::with('classrooms.students.courses')`) of a few parents
  can take twice as long as separate queries: SQLite reads the whole pivot table once. From about a hundred parents
  on it is as fast; `->withoutJoins()` keeps such a query on separate queries.
- On PostgreSQL, a query that joins more than about five relations takes milliseconds to plan: the planner tries
  every join order up to `join_collapse_limit`. With the database on the same machine this can cancel what the saved
  queries gain (in one real application, a detail page joining nine relations planned in 13 ms instead of 2 ms);
  over a network the saved round trips still win. Load some of those relations separately with
  `joinEager(['relation' => false])` or the model's `$eagerJoin` array.

## Testing

```bash
composer test                  # SQLite
composer test:all              # SQLite, MySQL and PostgreSQL, with the 100% coverage check
composer docs:check            # the generated documentation is up to date
```

MySQL and PostgreSQL need an `eager_join_test` database (`EAGER_JOIN_MYSQL_*` and `EAGER_JOIN_PGSQL_*` set the
connection).

## License

MIT
