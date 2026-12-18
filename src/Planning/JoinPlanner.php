<?php

namespace Sineld\EagerJoin\Planning;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;
use Sineld\EagerJoin\Support\SchemaCache;

/**
 * Turns the eager loads of a query into one joined query, or explains why a relation cannot be joined.
 *
 * @internal
 */
final class JoinPlanner
{
    /** @var array<string, string> relation path (or "*" for the whole query) => reason */
    public array $fallbacks = [];

    /** @var array<string, string> the fallbacks configuration did not ask for */
    public array $unexpected = [];

    private int $aliasCount = 0;

    /** @var (Closure(string): Builder)|null */
    private ?Closure $parentKeys = null;

    /** @var array<int, Node> */
    private array $toMany = [];

    /** @var array<int, mixed> */
    private array $baseColumns;

    private string $table;

    private string $fromReference;

    /**
     * @param  array<int, mixed>  $columns
     * @param  array<string, string|false>  $joinTypes  relation path => inner|left, or false for a separate query
     */
    public function __construct(
        private readonly EloquentBuilder $builder,
        array $columns,
        private readonly array $joinTypes = [],
    ) {
        $this->table = $builder->getModel()->getTable();
        $this->baseColumns = $builder->getQuery()->columns ?? $columns;
        $from = $builder->getQuery()->from;
        $this->fromReference = is_string($from) ? self::sourceName($from) : $this->table;
    }

    public function plan(): ?JoinPlan
    {
        $base = clone $this->builder->getQuery();
        $base->columns = $this->baseColumns;

        if ($reason = $this->unsupportedBase($base)) {
            return $this->fallbackAll($reason);
        }

        $keyName = $this->builder->getModel()->getKeyName();
        // A model may have no key ($primaryKey = null), or a key its table lacks (a table without an id column).
        $hasKey = $keyName !== null && $this->baseHas($keyName) && $this->tableHas($base, $keyName);
        $keyName ??= '';

        if ($base->distinct && ($base->joins || ! $hasKey)) {
            // The row number of a wrapped query would make every row distinct.
            return $this->fallbackAll('the parent query selects distinct rows without its own key');
        }

        if (($base->limit !== null || $base->offset !== null) && $hasKey) {
            // The joined query and the queries narrowing related rows run the parent query apart: ties must not
            // let them pick different rows.
            $base->orderBy($this->fromReference.'.'.$keyName);
        }

        $this->parentKeys = $hasKey || ($base->limit === null && $base->offset === null) ? $this->parentKeys(clone $base) : null;
        $nodes = [];

        foreach ($this->builder->getEagerLoads() as $name => $constraints) {
            if (! str_contains($name, '.') && $node = $this->node($this->builder, $name, $constraints, $name, null, 1)) {
                $nodes[] = $node;
            }
        }

        if ($nodes === []) {
            return null;
        }

        $flat = self::flatten($nodes);
        $multiplies = array_filter($flat, fn (Node $node) => $node->multiplies) !== [];

        if ($multiplies && ! $hasKey) {
            return $this->fallbackAll("the parent query does not select its key [{$keyName}]");
        }

        $mode = config('eager-join.parent_wrap', 'auto');
        $wrap = $this->needsWrap($base, $multiplies);

        if ($wrap && $mode === 'never') {
            return $this->fallbackAll('the parent query has to be wrapped but parent_wrap is never', true);
        }

        $wrap = $wrap || $mode === 'always';
        $keyName = $hasKey ? $keyName : null;
        // A page of plain rows needs no row numbers: computing them makes MySQL sort every row before the LIMIT.
        $page = $wrap && $mode !== 'always' && $this->pageOnly($base);

        if ($wrap && $alias = $this->orderedByAlias($base)) {
            return $this->fallbackAll("the parent query is ordered by the selected alias [{$alias}]");
        }

        return new JoinPlan($this->assemble($base, $flat, $wrap, $keyName, $page), $nodes, $flat, $wrap && ! $page, $keyName);
    }

    private function unsupportedBase(Builder $base): ?string
    {
        return match (true) {
            ! is_string($base->from) => 'the parent query selects from an expression',
            (bool) $base->unions => 'the parent query uses unions',
            $base->lock !== null => 'the parent query locks its rows',
            $base->joins && in_array('*', $base->columns, true) => 'the parent query joins other tables and selects *',
            default => null,
        };
    }

    /**
     * The order of a wrapped query moves into row_number() over (...), where select aliases are unknown.
     */
    private function orderedByAlias(Builder $base): ?string
    {
        $grammar = $base->getGrammar();
        $aliases = [];

        foreach ($base->columns as $column) {
            if (preg_match('/\s+as\s+[`"\[]?(\w+)[`"\]]?$/i', (string) $grammar->getValue($column), $match)) {
                $aliases[] = $match[1];
            }
        }

        foreach ($base->orders ?? [] as $order) {
            if (isset($order['column']) && is_string($order['column']) && in_array($order['column'], $aliases, true)) {
                return $order['column'];
            }
        }

        return null;
    }

    /**
     * Whether the parent query only needs wrapping for its limit: its own rows, ordered by its own columns.
     */
    private function pageOnly(Builder $base): bool
    {
        if ($base->groups || $base->havings || $base->distinct || $base->joins || $this->fromReference !== $base->from || $this->fromReference !== $this->table
            || array_filter($base->columns, fn ($column) => ! in_array($column, ['*', "{$this->table}.*"], true)) !== []) {
            return false;
        }

        foreach ($base->orders ?? [] as $order) {
            if (! isset($order['column']) || ! is_string($order['column']) || substr_count($order['column'], '.') > (int) str_starts_with($order['column'], "{$this->table}.")) {
                return false;
            }
        }

        return true;
    }

    private function needsWrap(Builder $base, bool $multiplies): bool
    {
        return $base->groups
            || $base->havings
            || $base->distinct
            || $base->joins
            || $this->fromReference !== $base->from
            || $this->fromReference !== $this->table
            || ($multiplies && ($base->limit !== null || $base->offset !== null));
    }

    private function node(EloquentBuilder $parentBuilder, string $name, Closure $constraints, string $path, ?Node $parent, int $depth): ?Node
    {
        try {
            if (($this->joinTypes[$path] ?? null) === false) {
                throw new CannotJoin('it is loaded separately as asked', true);
            }

            if ($depth > (int) config('eager-join.to_many.max_depth', 3)) {
                throw new CannotJoin('it is nested deeper than to_many.max_depth', true);
            }

            $relation = $parentBuilder->getRelation($name);
            $kind = RelationKind::of($relation);

            if ($kind === null) {
                throw new CannotJoin('its relation type ['.$relation::class.'] is not supported');
            }

            if (! config("eager-join.relations.{$kind}", true)) {
                throw new CannotJoin("the [{$kind}] relation type is disabled", true);
            }

            $node = new Node($name, $path, $relation, $parent);

            $relation instanceof MorphTo
                ? $this->planMorphTo($node, $relation, $constraints)
                : $this->planRelation($node, $relation, $constraints, $depth);

            return $node;
        } catch (CannotJoin $e) {
            $this->fallbacks[$path] = $e->getMessage();

            if (! $e->configured) {
                $this->unexpected[$path] = $e->getMessage();
            }

            return null;
        }
    }

    private function planRelation(Node $node, Relation $relation, Closure $constraints, int $depth): void
    {
        [$key, $parentAttribute] = RelationKind::keys($relation);

        $this->requireParentAttribute($node->parent, $parentAttribute);

        $node->eloquent = $eloquent = $relation->getQuery();
        $this->requireSameConnection($eloquent);
        $this->removeEagerKeys($relation, $node->parent, $parentAttribute);

        $constraints($relation);

        $captured = $this->capture($eloquent, fn () => $relation->getEager());

        $this->prepare($node, $captured, $key);
        $node->parentAttribute = $parentAttribute;
        $node->multiplies = RelationKind::multiplies($relation);
        $node->toMany = RelationKind::toMany($relation);
        $node->joinType = $this->joinType($node, $relation);

        if ($node->multiplies && $node->keyNameIndex === null) {
            // Without its key, two equal related rows could not be told from one row repeated by the join.
            throw new CannotJoin('its query does not select the key of its model');
        }

        if ($relation instanceof BelongsToMany) {
            // Pivot rows of the same two models with other pivot values are separate models.
            $node->pivotIndexes = array_keys(array_filter($node->names, fn (string $name) => str_starts_with($name, 'pivot_')));
        }

        if ($node->multiplies) {
            $this->orders($node);
        }

        if ($node->toMany) {
            $this->acceptToMany($node);
        }

        foreach ($eloquent->getEagerLoads() as $name => $childConstraints) {
            if (! str_contains($name, '.') && $child = $this->node($eloquent, $name, $childConstraints, "{$node->path}.{$name}", $node, $depth + 1)) {
                $node->children[] = $child;
            }
        }

        $node->remainingEagerLoads = array_diff_key(
            $eloquent->getEagerLoads(),
            array_flip(array_map(fn (Node $child) => $child->name, $node->children)),
        );
    }

    private function planMorphTo(Node $node, MorphTo $relation, Closure $constraints): void
    {
        $node->typeAttribute = $relation->getMorphType();
        $node->parentAttribute = $relation->getForeignKeyName();

        $this->requireParentAttribute($node->parent, $node->typeAttribute);
        $this->requireParentAttribute($node->parent, $node->parentAttribute);

        $constraints($relation);

        [$ownerKey, $eagerLoads, $eagerLoadCounts, $typeConstraints] = (fn () => [
            $this->ownerKey, $this->morphableEagerLoads, $this->morphableEagerLoadCounts, $this->morphableConstraints,
        ])->call($relation);

        $parentClass = ($node->parent?->relation->getRelated() ?? $this->builder->getModel())::class;

        $types = array_unique(array_map(
            fn (string $type) => Relation::getMorphedModel($type) ?? $type,
            [
                ...config('eager-join.morph_to.types', [])[$parentClass][$node->name] ?? [],
                ...array_keys($eagerLoads),
                ...array_keys($eagerLoadCounts),
                ...array_keys($typeConstraints),
            ],
        ));

        if ($types === []) {
            throw new CannotJoin('its morph types are unknown; list them in morph_to.types or name them with morphWith() or constrain()');
        }

        foreach ($types as $class) {
            $instance = new $class;

            $query = $instance->newQuery();
            (fn () => $this->replayMacros($query))->call($relation); // protected on Laravel 12

            $query->mergeConstraintsFrom($relation->getQuery())
                ->with(array_merge($relation->getQuery()->getEagerLoads(), (array) ($eagerLoads[$class] ?? [])))
                ->withCount((array) ($eagerLoadCounts[$class] ?? []));

            if ($callback = $typeConstraints[$class] ?? null) {
                $callback($query);
            }

            $this->requireSameConnection($query);
            $this->requireComparableKeys($query, $parentClass, $node->parentAttribute, $ownerKey ?? $instance->getKeyName());

            $segment = new Node($node->name, $node->path, $relation, $node->parent);
            $segment->eloquent = $query;
            $segment->typeValue = $instance->getMorphClass();

            $this->prepare($segment, $this->capture($query, fn () => $query->get()), $ownerKey ?? $instance->getKeyName());

            $node->segments[$segment->typeValue] = $segment;
        }

        $node->multiplies = $ownerKey !== null;
    }

    /**
     * Rename the captured columns so they cannot clash with the parent query, and find the join key.
     */
    private function prepare(Node $node, CapturedQuery $captured, string $key): void
    {
        $query = $captured->query;

        $reason = match (true) {
            $query->limit !== null || $query->offset !== null => 'its query has a limit or offset for all parents',
            (bool) $query->unions => 'its query uses unions',
            $query->groups || $query->havings => 'its query is grouped',
            $query->joins && in_array('*', $captured->columns, true) => 'its query joins other tables and selects *',
            default => null,
        };

        if ($reason) {
            throw new CannotJoin($reason);
        }

        $node->alias = 'ej'.++$this->aliasCount;
        $node->query = $query;

        $this->columns($node, $query, $captured->columns);

        $node->keyIndex = $node->index($key) ?? throw new CannotJoin("its query does not select [{$key}]");
        $relatedKey = $node->eloquent->getModel()->getKeyName();
        $node->keyNameIndex = $relatedKey === null ? null : $node->index($relatedKey);
    }

    /**
     * @param  array<int, mixed>  $columns
     */
    private function columns(Node $node, Builder $query, array $columns): void
    {
        $grammar = $query->getGrammar();
        $from = $query->from;
        $reference = self::sourceName($from);
        $pairs = [];

        foreach ($columns as $column) {
            if ($column instanceof Expression) {
                if (! preg_match('/^(.*)\s+as\s+[`"\[]?(\w+)[`"\]]?$/is', (string) $grammar->getValue($column), $match)) {
                    throw new CannotJoin('its query selects an expression without an alias');
                }

                $pairs[] = [new Expression($match[1]), $match[2]];
            } elseif ($column === '*' || str_ends_with($column, '.*')) {
                $table = $column === '*' ? $reference : substr($column, 0, -2);
                $listing = SchemaCache::columns($query->getConnection(), $table === $reference ? Str::before($from, ' ') : $table);

                if ($listing === []) {
                    throw new CannotJoin("its query selects [{$column}] but the columns of that table are unknown");
                }

                foreach ($listing as $name) {
                    $pairs[] = ["{$table}.{$name}", $name];
                }
            } elseif (preg_match('/^(.+?)\s+as\s+(.+)$/i', $column, $match)) {
                $pairs[] = [$match[1], $match[2]];
            } else {
                $pairs[] = [$column, Str::afterLast($column, '.')];
            }
        }

        $query->columns = [];

        foreach ($pairs as $i => [$expression, $name]) {
            $alias = "__{$node->alias}_{$i}";

            $query->columns[] = $expression instanceof Expression
                ? new Expression($grammar->getValue($expression).' as '.$grammar->wrap($alias))
                : "{$expression} as {$alias}";

            $node->names[] = $name;
            $node->aliases[] = $alias;
            $node->expressions[] = $expression;
        }
    }

    /**
     * Repeat the order of a multiplying relation on the outer query, so its rows keep their order per parent.
     */
    private function orders(Node $node): void
    {
        $query = $node->query;
        $orders = $query->orders ?? [];

        if ($orders === [] && $node->keyNameIndex !== null) {
            $node->orders[] = [$node->aliases[$node->keyNameIndex], 'asc'];
        }

        foreach ($orders as $i => $order) {
            if (! isset($order['column']) || $order['column'] instanceof Expression) {
                throw new CannotJoin('its query is ordered by a raw expression');
            }

            $index = $this->findColumn($node, $order['column']);

            if ($index === null) {
                $alias = "__{$node->alias}_o{$i}";
                $query->columns[] = "{$order['column']} as {$alias}";
            } else {
                $alias = $node->aliases[$index];
            }

            $node->orders[] = [$alias, $order['direction']];
        }
    }

    private function findColumn(Node $node, string $column): ?int
    {
        $candidates = str_contains($column, '.')
            ? [$column]
            : [$column, self::sourceName($node->query->from).'.'.$column];

        foreach ($node->expressions as $i => $expression) {
            if (in_array($expression, $candidates, true)) {
                return $i;
            }
        }

        return null;
    }

    private function joinType(Node $node, Relation $relation): string
    {
        if ($node->parent?->joinType === 'left') {
            return 'left';
        }

        if (isset($this->joinTypes[$node->path])) {
            return $this->joinTypes[$node->path];
        }

        $guaranteed = $relation instanceof BelongsTo
            && ! $node->multiplies
            && config('eager-join.infer_inner_joins', true)
            && $node->query->wheres === []
            && ! $node->query->joins
            && SchemaCache::isRequiredForeignKey(
                $node->query->getConnection(),
                $relation->getParent()->getTable(),
                $relation->getForeignKeyName(),
                $relation->getRelated()->getTable(),
                $relation->getOwnerKeyName(),
            );

        return $guaranteed ? 'inner' : 'left';
    }

    private function acceptToMany(Node $node): void
    {
        $set = [...$this->toMany, $node];

        $branches = array_filter($set, function (Node $candidate) use ($set) {
            foreach ($set as $other) {
                if ($other->hasAncestor($candidate)) {
                    return false;
                }
            }

            return true;
        });

        if (count($branches) > (int) config('eager-join.to_many.max_per_query', 1)) {
            throw new CannotJoin('it would add another independent to-many join (to_many.max_per_query)', true);
        }

        $this->toMany[] = $node;
    }

    /**
     * Run the relation's own eager query up to the point where it would hit the database.
     */
    private function capture(EloquentBuilder $eloquent, Closure $run): CapturedQuery
    {
        $original = $eloquent->getQuery();

        if ($original::class !== Builder::class) {
            throw new CannotJoin('its query builder ['.$original::class.'] is not the default one');
        }

        $eloquent->setQuery(CapturingQuery::copy($original));

        try {
            $run();
        } catch (CapturedQuery $captured) {
            return $captured;
        } finally {
            $eloquent->setQuery($original);
        }

        throw new CannotJoin('its relation did not run a query');
    }

    /**
     * Add the relation's eager constraints without parent keys, then drop the empty "where in" they produce.
     */
    private function removeEagerKeys(Relation $relation, ?Node $parent, string $parentAttribute): void
    {
        $queries = [$relation->getQuery()->getQuery()];

        if (method_exists($relation, 'isOneOfMany') && $relation->isOneOfMany()) {
            $queries[] = $relation->getOneOfManySubQuery()->getQuery();
        }

        $counts = array_map(fn (Builder $query) => count($query->wheres), $queries);

        $relation->addEagerConstraints([]);

        foreach ($queries as $i => $query) {
            $removed = array_filter(
                $query->wheres,
                fn (array $where, int $position) => $position >= $counts[$i]
                    && in_array($where['type'], ['In', 'InRaw'], true) && $where['values'] === [],
                ARRAY_FILTER_USE_BOTH,
            );
            $query->wheres = array_values(array_diff_key($query->wheres, $removed));

            // The aggregate of a one of many reads the whole table unless it is kept to the parents, as stock Eloquent does.
            if ($i === 1 && $removed !== [] && $keys = $this->keys($parent, $parentAttribute)) {
                $query->whereIn(reset($removed)['column'], $keys);
            }
        }

        (fn () => $this->eagerKeysWereEmpty = false)->call($relation);
    }

    private function requireParentAttribute(?Node $parent, string $attribute): void
    {
        $selected = $parent === null ? $this->baseHas($attribute) : $parent->index($attribute) !== null;

        if (! $selected) {
            throw new CannotJoin("its parent query does not select [{$attribute}]");
        }
    }

    /**
     * PostgreSQL does not compare an integer key with a string morph id (stock Eloquent binds the keys instead).
     */
    private function requireComparableKeys(EloquentBuilder $query, string $parentClass, string $morphKey, string $ownerKey): void
    {
        $connection = $query->getConnection();

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $morphType = SchemaCache::type($connection, (new $parentClass)->getTable(), $morphKey);
        $ownerType = SchemaCache::type($connection, $query->getModel()->getTable(), $ownerKey);

        if ($morphType !== $ownerType) {
            throw new CannotJoin("its morph key [{$morphKey}] is {$morphType}, but the key of [".$query->getModel()::class."] is {$ownerType}");
        }
    }

    private function requireSameConnection(EloquentBuilder $query): void
    {
        if ($query->getConnection()->getName() !== $this->builder->getConnection()->getName()) {
            throw new CannotJoin('it uses another database connection');
        }
    }

    /**
     * Whether the parent table has the column, when the parent query only reaches it through "*".
     */
    private function tableHas(Builder $base, string $column): bool
    {
        $selected = array_filter($this->baseColumns, fn ($selected) => is_string($selected)
            && ! in_array($selected, ['*', "{$this->fromReference}.*"], true)
            && ($selected === $column || $selected === "{$this->fromReference}.{$column}" || preg_match('/\s+as\s+'.preg_quote($column, '/').'$/i', $selected)));

        if ($selected !== []) {
            return true;
        }

        $listing = SchemaCache::columns($base->getConnection(), Str::before($base->from, ' '));

        return $listing === [] || in_array($column, $listing, true);
    }

    private function baseHas(string $attribute): bool
    {
        foreach ($this->baseColumns as $column) {
            if ($column instanceof Expression) {
                continue;
            }

            if (in_array($column, ['*', "{$this->fromReference}.*", $attribute, "{$this->fromReference}.{$attribute}"], true)
                || preg_match('/\s+as\s+'.preg_quote($attribute, '/').'$/i', $column)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, Node>  $flat
     */
    private function assemble(Builder $base, array $flat, bool $wrap, ?string $keyName, bool $page): Builder
    {
        foreach ($flat as $node) {
            foreach ($node->parts() as $part) {
                $this->narrow($node, $part);
            }
        }

        if ($page) {
            $query = $base->newQuery()->fromSub($base, $this->table)->select($this->table.'.*');

            foreach ($base->orders as $order) {
                $query->orderBy($this->table.'.'.Str::afterLast($order['column'], '.'), $order['direction']);
            }
        } elseif ($wrap) {
            [$order, $bindings] = $this->rowNumberOrder($base, $keyName);

            $base->selectRaw("row_number() over ({$order}) as ".$base->getGrammar()->wrap('__ej_rn'), $bindings);

            $query = $base->newQuery()
                ->fromSub($base, $this->table)
                ->select($this->table.'.*')
                ->orderBy($this->table.'.__ej_rn');
        } else {
            $query = $base;

            if ($query->columns === ['*']) {
                $query->columns = [$this->table.'.*'];
            }

            if (! $query->orders && $keyName !== null) {
                $query->orderBy($this->table.'.'.$keyName);
            }
        }

        foreach ($flat as $node) {
            foreach ($node->parts() as $part) {
                $query->joinSub($part->query, $part->alias, function (JoinClause $join) use ($node, $part) {
                    $join->on($part->alias.'.'.$part->aliases[$part->keyIndex], '=', $this->reference($node->parent, $node->parentAttribute));

                    if ($node->isMorph()) {
                        $join->where($this->reference($node->parent, $node->typeAttribute), '=', $part->typeValue);
                    }
                }, null, null, $node->joinType);

                $query->addSelect(array_map(fn (string $alias) => $part->alias.'.'.$alias, $part->aliases));
            }

            foreach ($node->orders as [$alias, $direction]) {
                $query->orderBy($node->alias.'.'.$alias, $direction);
            }
        }

        return $query;
    }

    /**
     * A query for the values of a parent query column, or null when narrowing to the parent query would not pay off.
     *
     * @return (Closure(string): Builder)|null
     */
    private function parentKeys(Builder $base): ?Closure
    {
        $selective = $base->wheres || $base->joins || $base->limit !== null || $base->offset !== null;
        $all = array_intersect(array_filter($base->columns, is_string(...)), ['*', "{$this->fromReference}.*"]) !== [];

        if (! $selective || ! $all) {
            return null;
        }

        if ($base->limit === null && $base->offset === null && ! $base->groups && ! $base->havings && ! $base->distinct) {
            $base->reorder();

            return fn (string $attribute) => (clone $base)->select("{$this->fromReference}.{$attribute}");
        }

        // MySQL refuses LIMIT inside IN (...), but not inside a derived table.
        return fn (string $attribute) => $base->newQuery()->fromSub($base, 'ej_p')->select("ej_p.{$attribute}");
    }

    /**
     * Keep a related query to the rows of its parents, as the WHERE IN of stock eager loading does,
     * so the database can use the join key's index instead of reading the whole related table.
     */
    private function narrow(Node $node, Node $part): void
    {
        // A single table query is merged into the outer query by every supported database, which then uses
        // the index on its own; a filter there only gets in the planner's way (MySQL turns it into a full scan).
        if (! $part->query->joins && ! $part->query->groupLimit && ! $part->query->distinct) {
            return;
        }

        // For a morph to the keys of every type are kept: a superset, which only filters less.
        if ($keys = $this->keys($node->parent, $node->parentAttribute)) {
            $part->query->whereIn($part->expressions[$part->keyIndex], $keys);
            $part->narrowed = true;
        }
    }

    /**
     * A query for the values of an attribute of the parent rows, or null when it would not narrow anything.
     */
    private function keys(?Node $parent, string $attribute): ?Builder
    {
        if ($parent === null) {
            return $this->parentKeys ? ($this->parentKeys)($attribute) : null;
        }

        // Narrowing through an unnarrowed (single table) parent was tried: SQLite then expects the materialized
        // query to be small, skips its automatic index and scans it for every row (nine times slower at 1,000 parents).
        if (! $parent->narrowed && ! $parent->query->wheres && ! $parent->query->joins) {
            return null;
        }

        return $parent->query->newQuery()
            ->fromSub(clone $parent->query, 'ej_p')
            ->select('ej_p.'.$parent->aliasOf($attribute));
    }

    /**
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function rowNumberOrder(Builder $base, ?string $keyName): array
    {
        $grammar = $base->getGrammar();
        $order = (fn () => $this->compileOrders($base, $base->orders ?? []))->call($grammar);

        if ($order === '' && $keyName !== null) {
            $order = 'order by '.$grammar->wrap($this->fromReference.'.'.$keyName);
        }

        return [$order, $base->getRawBindings()['order']];
    }

    private function reference(?Node $parent, string $attribute): string
    {
        return $parent === null
            ? $this->table.'.'.$attribute
            : $parent->alias.'.'.$parent->aliasOf($attribute);
    }

    private function fallbackAll(string $reason, bool $configured = false): null
    {
        $this->fallbacks['*'] = $reason;

        if (! $configured) {
            $this->unexpected['*'] = $reason;
        }

        return null;
    }

    /**
     * @param  array<int, Node>  $nodes
     * @return array<int, Node>
     */
    private static function flatten(array $nodes): array
    {
        $flat = [];

        foreach ($nodes as $node) {
            $flat[] = $node;
            array_push($flat, ...self::flatten($node->children));
        }

        return $flat;
    }

    /**
     * The name a "table as alias" source is referred to by.
     */
    private static function sourceName(string $from): string
    {
        return preg_match('/\s+as\s+(\S+)$/i', $from, $match) ? $match[1] : $from;
    }
}
