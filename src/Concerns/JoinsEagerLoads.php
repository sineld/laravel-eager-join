<?php

namespace Sineld\EagerJoin\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Sineld\EagerJoin\Events\RelationNotJoined;
use Sineld\EagerJoin\Exceptions\RelationNotJoinedException;
use Sineld\EagerJoin\Planning\CapturingQuery;
use Sineld\EagerJoin\Planning\Hydrator;
use Sineld\EagerJoin\Planning\JoinPlanner;

/**
 * Adds join-based eager loading to an Eloquent builder.
 *
 * @mixin Builder
 */
trait JoinsEagerLoads
{
    /**
     * Per-query override: true forces joins, false forces stock eager loading, null follows config.
     */
    protected ?bool $joinEager = null;

    /**
     * @var array<string, string|false> relation path => inner|left, or false for a separate query
     */
    protected array $joinTypes = [];

    /**
     * @var array<int, string> top level eager loads the last getModels() call already loaded
     */
    protected array $joinedEagerLoads = [];

    /**
     * @var array<string, Closure|null> relations withWhereHas() would inner join => the eager load it registered
     */
    protected array $whereHasJoins = [];

    /**
     * Turn the eager loads into joins, optionally with a join type per relation path
     * (false loads that relation with a separate query).
     *
     * @param  bool|array<string, string|false>  $enabled  e.g. ['posts' => 'inner', 'roles' => false]
     */
    public function joinEager(bool|array $enabled = true): static
    {
        if (is_array($enabled)) {
            $this->joinTypes = array_merge($this->joinTypes, self::joinTypes($enabled));
            $enabled = true;
        }

        $this->joinEager = $enabled;

        return $this;
    }

    public function withoutJoins(): static
    {
        return $this->joinEager(false);
    }

    /**
     * Parents without a matching relation are filtered out anyway, so the relation can be inner joined.
     */
    public function withWhereHas($relation, ?Closure $callback = null, $operator = '>=', $count = 1)
    {
        $requiresMatch = match ($operator) {
            '>=', '=' => $count >= 1,
            '>' => $count >= 0,
            default => false,
        };

        $result = parent::withWhereHas($relation, $callback, $operator, $count);

        // Only the first relation of a nested path: with('a.b' => ...) loads every [a], with or without a [b].
        // The eager load it registered is kept, so a later with() that changes it can be told apart.
        if ($requiresMatch) {
            $name = Str::before(Str::before($relation, ':'), '.');
            $this->whereHasJoins[$name] = $this->eagerLoad[$name] ?? null;
        }

        return $result;
    }

    /**
     * The inner joins withWhereHas() asked for that are still safe: the query must not have an "or" condition
     * (a parent it matches may have no related row) and the eager load must still be the one withWhereHas()
     * registered (a later with() could load fewer related rows than the whereHas() requires).
     *
     * @return array<string, string>
     */
    protected function whereHasJoinTypes(): array
    {
        if ($this->whereHasJoins === [] || ! self::hasClausesAreRequired($this->query->wheres)) {
            return [];
        }

        $types = [];

        foreach ($this->whereHasJoins as $name => $constraints) {
            if ($constraints !== null && ($this->eagerLoad[$name] ?? null) === $constraints) {
                $types[$name] = 'inner';
            }
        }

        return $types;
    }

    /**
     * Whether every whereHas() clause must hold for a parent to be returned: no "or" next to it, at the top level or in
     * the group that holds it. Global scopes put the conditions of a query with an "or" in such a group. A group
     * without a whereHas() clause (where(fn ($q) => $q->where(...)->orWhere(...))) is joined with "and" and is safe.
     *
     * @param  array<int, array<string, mixed>>  $wheres
     */
    private static function hasClausesAreRequired(array $wheres): bool
    {
        foreach ($wheres as $where) {
            $boolean = strtolower((string) ($where['boolean'] ?? 'and'));

            if (str_starts_with($boolean, 'or')) {
                return false;
            }

            if (($where['type'] ?? null) === 'Nested' && self::hasHasClause($where['query']->wheres)
                && (str_contains($boolean, 'not') || ! self::hasClausesAreRequired($where['query']->wheres))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the conditions may hold a whereHas() clause: an exists subquery, or a count subquery
     * (has('relation', '>=', 2)).
     *
     * @param  array<int, array<string, mixed>>  $wheres
     */
    private static function hasHasClause(array $wheres): bool
    {
        foreach ($wheres as $where) {
            $type = $where['type'] ?? null;

            if (in_array($type, ['Exists', 'NotExists'], true)
                || ($type === 'Basic' && $where['column'] instanceof Expression)
                || ($type === 'Nested' && self::hasHasClause($where['query']->wheres))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this query should turn its eager loads into joins.
     */
    public function shouldJoinEagerLoads(): bool
    {
        // While a relation query is being captured it must run exactly as Eloquent would run it.
        if ($this->query instanceof CapturingQuery) {
            return false;
        }

        if ($this->joinEager !== null) {
            return $this->joinEager;
        }

        $model = $this->getModel();

        $connections = config('eager-join.connections');

        return config('eager-join.enabled', false)
            && ! in_array($model::class, config('eager-join.except_models', []), true)
            && ($connections === null || in_array($this->getConnection()->getName(), (array) $connections, true))
            // $eagerJoin may be protected on the model, so read it in the model's scope.
            && (fn () => $this->eagerJoin ?? true)->call($model) !== false;
    }

    public function getModels($columns = ['*'])
    {
        $this->joinedEagerLoads = [];

        if ($this->eagerLoad === [] || ! $this->shouldJoinEagerLoads()) {
            return parent::getModels($columns);
        }

        $planner = $this->newJoinPlanner($columns);
        $plan = $planner->plan();
        $this->reportFallbacks($planner);

        if ($plan === null) {
            return parent::getModels($columns);
        }

        $this->joinedEagerLoads = $plan->joinedNames();

        return (new Hydrator($this, $plan))->models();
    }

    public function eagerLoadRelations(array $models)
    {
        if ($this->joinedEagerLoads === []) {
            return parent::eagerLoadRelations($models);
        }

        $eagerLoad = $this->eagerLoad;
        $this->eagerLoad = array_diff_key($eagerLoad, array_flip($this->joinedEagerLoads));

        if ($this->eagerLoad === []) {
            $this->eagerLoad = $eagerLoad;

            return $models;
        }

        try {
            return Hydrator::inEagerLoadOrder(parent::eagerLoadRelations($models), $eagerLoad);
        } finally {
            $this->eagerLoad = $eagerLoad;
        }
    }

    /**
     * Describe the joined query without running it.
     *
     * @return array{sql: string|null, joins: array<string, string>, fallbacks: array<string, string>}
     */
    public function explainJoins($columns = ['*']): array
    {
        $planner = $this->applyScopes()->newJoinPlanner($columns);
        $plan = $planner->plan();

        return [
            'sql' => $plan?->query->toRawSql(),
            'joins' => $plan?->joinTypes() ?? [],
            'fallbacks' => $planner->fallbacks,
        ];
    }

    protected function newJoinPlanner($columns): JoinPlanner
    {
        // $eagerJoin may be protected on the model, so read it in the model's scope.
        $modelTypes = (fn () => $this->eagerJoin ?? null)->call($this->getModel());

        return new JoinPlanner($this, Arr::wrap($columns), [
            ...is_array($modelTypes) ? self::joinTypes($modelTypes) : [],
            ...$this->whereHasJoinTypes(),
            ...$this->joinTypes,
        ]);
    }

    private function reportFallbacks(JoinPlanner $planner): void
    {
        $model = $this->getModel()::class;

        foreach ($planner->fallbacks as $path => $reason) {
            event(new RelationNotJoined($model, $path, $reason, ! isset($planner->unexpected[$path])));

            if (config('eager-join.log_fallbacks')) {
                logger()->debug("eager-join: [{$path}] is loaded with a separate query because {$reason}.");
            }
        }

        if ($planner->unexpected !== [] && config('eager-join.strict')) {
            throw new RelationNotJoinedException($model, $planner->unexpected);
        }
    }

    /**
     * @param  array<string, mixed>  $types
     * @return array<string, string|false>
     */
    private static function joinTypes(array $types): array
    {
        foreach ($types as $path => $type) {
            if (! in_array($type, ['inner', 'left', false], true)) {
                throw new InvalidArgumentException("The join type of [{$path}] must be inner, left or false, [".var_export($type, true).'] given.');
            }
        }

        return $types;
    }
}
