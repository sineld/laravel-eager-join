<?php

namespace Sineld\EagerJoin;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Sineld\EagerJoin\Console\CacheCommand;
use Sineld\EagerJoin\Console\DoctorCommand;
use Sineld\EagerJoin\Console\ExplainCommand;
use Sineld\EagerJoin\Planning\Hydrator;
use Sineld\EagerJoin\Support\SchemaCache;

class EagerJoinServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/eager-join.php', 'eager-join');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/eager-join.php' => config_path('eager-join.php'),
        ], 'eager-join-config');

        $this->commands([CacheCommand::class, DoctorCommand::class, ExplainCommand::class]);

        Event::listen(MigrationsEnded::class, fn () => SchemaCache::flush());
        // With a cache store, long running processes pick up a flush made by another process (one cache read).
        Event::listen(['Illuminate\\Queue\\Events\\JobProcessing', 'Laravel\\Octane\\Events\\RequestReceived'], fn () => SchemaCache::refreshIfStale());
        Event::listen(StatementPrepared::class, fn (StatementPrepared $event) => Hydrator::statementPrepared($event));

        if (config('eager-join.enabled') && config('eager-join.mode') === 'global') {
            static::useGlobally();
        }
    }

    /**
     * Point the base model's builder at the join builder. Models that do not
     * redeclare $builder (or use #[UseEloquentBuilder]) share this static.
     */
    public static function useGlobally(string $builder = JoinEagerBuilder::class): void
    {
        Closure::bind(static fn () => Model::$builder = $builder, null, Model::class)();
    }
}
