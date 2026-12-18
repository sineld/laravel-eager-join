<?php

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Sineld\EagerJoin\EagerJoinServiceProvider;
use Sineld\EagerJoin\Support\SchemaCache;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\Photo;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\Student;

beforeEach(fn () => $this->useConnection('sqlite'));

it('keeps the schema in the configured cache store and drops it after migrations', function () {
    config(['eager-join.schema_cache.store' => 'array']);
    SchemaCache::flush();

    expect(SchemaCache::columns(DB::connection(), 'profiles'))->toBe(['id', 'bio', 'avatar', 'student_id', 'created_at', 'updated_at'])
        ->and(Cache::store('array')->has('eager-join:1:sqlite.'.DB::connection()->getDatabaseName().'.profiles'))->toBeTrue();

    event(new MigrationsEnded('up'));

    expect(Cache::store('array')->get('eager-join:version'))->toBe(2);
});

it('reads the schema again in a running worker after another process flushed the cache store', function () {
    config(['eager-join.schema_cache.store' => 'array']);
    SchemaCache::flush();
    SchemaCache::columns(DB::connection(), 'profiles');
    DB::statement('alter table profiles add column nickname varchar(255)');

    try {
        $job = fn () => event(new JobProcessing('sync', new SyncJob(app(), '{}', 'sync', 'default')));

        $job();
        expect(SchemaCache::columns(DB::connection(), 'profiles'))->not->toContain('nickname');

        // What a migrate run by a deploy, in another process, leaves in the shared store.
        Cache::store('array')->increment('eager-join:version');
        $job();

        expect(SchemaCache::columns(DB::connection(), 'profiles'))->toContain('nickname');
    } finally {
        DB::statement('alter table profiles drop column nickname');
        SchemaCache::flush();
    }
});

it('reads no schema per job without a cache store', function () {
    config(['eager-join.schema_cache.store' => null]);
    SchemaCache::forgetLocal();
    SchemaCache::columns(DB::connection(), 'profiles');

    DB::enableQueryLog();
    event(new JobProcessing('sync', new SyncJob(app(), '{}', 'sync', 'default')));
    SchemaCache::columns(DB::connection(), 'profiles');

    expect(DB::getQueryLog())->toBe([]);
});

it('warms and clears the schema cache', function () {
    $this->artisan('eager-join:cache')->expectsOutputToContain('Cached the schema of')->assertSuccessful();
    $this->artisan('eager-join:cache', ['--clear' => true])->expectsOutputToContain('cleared')->assertSuccessful();
});

it('explains an eager load', function () {
    $model = Student::class;

    $this->artisan('eager-join:explain', ['model' => $model, 'relations' => ['profile', 'courses']])
        ->expectsOutputToContain('LEFT JOIN')
        ->assertSuccessful();

    $this->artisan('eager-join:explain', ['model' => Photo::class, 'relations' => ['imageable']])
        ->expectsOutputToContain('No relation can be joined.')
        ->expectsOutputToContain('separate query')
        ->assertSuccessful();

    EagerJoinServiceProvider::useGlobally(Builder::class);

    $this->artisan('eager-join:explain', ['model' => $model, 'relations' => ['profile']])
        ->expectsOutputToContain('does not use the eager join builder')
        ->assertFailed();
});

it('lists models and how they eager load', function () {
    $this->artisan('eager-join:doctor', ['--path' => dirname(__DIR__)])
        ->expectsOutputToContain('Student')
        ->assertSuccessful();

    $this->artisan('eager-join:doctor', ['--path' => '/nonexistent'])->assertSuccessful();
});
