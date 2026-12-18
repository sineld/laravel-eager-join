<?php

return [

    // Master switch. When false, every query behaves exactly like stock Eloquent.
    'enabled' => env('EAGER_JOIN_ENABLED', false),

    // global: every model without its own builder uses the join builder (no code change).
    // opt-in: only models using the EagerLoadsWithJoins trait (or a builder using JoinsEagerLoads).
    'mode' => env('EAGER_JOIN_MODE', 'global'),

    // Connection names whose queries may join their eager loads; null allows every connection.
    'connections' => null,

    // Throw a RelationNotJoinedException when an eager load falls back to a separate query that configuration
    // did not ask for (useful in tests and CI). A RelationNotJoined event is dispatched for every fallback.
    'strict' => env('EAGER_JOIN_STRICT', false),

    // Relation types that may be turned into joins.
    'relations' => [
        'has_one' => true,
        'has_many' => true,
        'belongs_to' => true,
        'has_one_of_many' => true,
        'has_through' => true,
        'belongs_to_many' => true,
        'morph_one' => true,
        'morph_many' => true,
        'morph_to_many' => true,
        'morph_to' => true,
    ],

    // Use an INNER JOIN for a belongs-to whose foreign key is NOT NULL with a foreign key constraint
    // (every row has its parent). False keeps every inferred join a LEFT JOIN. Turn it off if rows may have been
    // written while foreign keys were not enforced: an orphaned row would be left out instead of getting a null relation.
    'infer_inner_joins' => true,

    'to_many' => [
        // Sibling to-many joins multiply rows (posts x roles); extra ones fall back to a separate query.
        'max_per_query' => 1,
        'max_depth' => 3,
    ],

    // auto | always | never: wrap the parent query in a derived table before joining.
    'parent_wrap' => 'auto',

    // Known morph types per morphTo relation, e.g. [Comment::class => ['commentable' => [Post::class, Video::class]]].
    'morph_to' => [
        'types' => [],
    ],

    'schema_cache' => [
        'store' => env('EAGER_JOIN_SCHEMA_CACHE_STORE'),
        'ttl' => 86400,
    ],

    // Models that never take part in joins (useful in global mode for vendor models).
    'except_models' => [],

    // Log why a relation could not be joined and fell back to a separate query.
    'log_fallbacks' => env('EAGER_JOIN_LOG_FALLBACKS', false),

];
