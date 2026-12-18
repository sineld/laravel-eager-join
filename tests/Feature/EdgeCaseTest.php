<?php

use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Sineld\EagerJoin\Support\SchemaCache;
use Sineld\EagerJoin\Tests\Fixtures\Edge\ActiveClassroom;
use Sineld\EagerJoin\Tests\Fixtures\Edge\ArchivedStudent;
use Sineld\EagerJoin\Tests\Fixtures\Edge\AuditEntry;
use Sineld\EagerJoin\Tests\Fixtures\Edge\EdgeAnnouncement;
use Sineld\EagerJoin\Tests\Fixtures\Edge\EdgeExam;
use Sineld\EagerJoin\Tests\Fixtures\Edge\EdgeStudent;
use Sineld\EagerJoin\Tests\Fixtures\Edge\KeylessAuditEntry;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\Announcement;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\Classroom;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\Exam;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\Photo;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\School;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\Student;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\Teacher;
use Sineld\EagerJoin\Tests\Helpers;
use Sineld\EagerJoin\Tests\TestCase;

beforeEach(fn () => $this->useConnection('sqlite'));

/**
 * Run the query with and without the package, expect the same models and return the joined run's queries.
 *
 * @return array<int, string>
 */
function sameAsStock(Closure $query, bool $ordered = false): array
{
    config(['eager-join.enabled' => false]);
    $stock = $query()->get();

    config(['eager-join.enabled' => true]);
    $query()->get(); // warm the schema cache
    [$joined, $queries] = Helpers::recordQueries(fn () => $query()->get());

    expect(Helpers::normalize($joined, $ordered))->toBe(Helpers::normalize($stock, $ordered));

    return $queries;
}

function fallbacks(Closure $query): array
{
    return $query()->explainJoins()['fallbacks'];
}

it('falls back for parent queries it cannot join', function (Closure $query, string $reason) {
    sameAsStock($query);

    expect(fallbacks($query))->toBe(['*' => $reason]);
})->with([
    'from an expression' => [fn () => Student::query()->from(new Expression('students'))->with('profile'), 'the parent query selects from an expression'],
    'unions' => [fn () => Student::with('profile')->whereKey(1)->union(Student::query()->whereKey(2)), 'the parent query uses unions'],
    'joins with *' => [fn () => Student::with('profile')->join('classrooms', 'classrooms.id', '=', 'students.classroom_id'), 'the parent query joins other tables and selects *'],
    'no parent key' => [fn () => EdgeExam::select('score')->with('sameScore'), 'the parent query does not select its key [id]'],
    'locks' => [fn () => Student::with('profile')->lockForUpdate(), 'the parent query locks its rows'],
    'distinct without key' => [fn () => Student::query()->select('classroom_id')->distinct()->with('homeroom'), 'the parent query selects distinct rows without its own key'],
    'ordered by an alias' => [fn () => Classroom::withCount('students')->orderByDesc('students_count')->orderBy('id')->with('students')->limit(3), 'the parent query is ordered by the selected alias [students_count]'],
]);

it('falls back for relations it cannot join', function (Closure $query, string $path, string $reason) {
    sameAsStock($query);

    expect(fallbacks($query))->toBe([$path => $reason]);
})->with([
    'unknown relation type' => [fn () => EdgeStudent::with('customExams'), 'customExams', 'its relation type [Sineld\EagerJoin\Tests\Fixtures\Edge\CustomRelation] is not supported'],
    'unknown morph types' => [fn () => Photo::with('imageable'), 'imageable', 'its morph types are unknown; list them in morph_to.types or name them with morphWith() or constrain()'],
    'limit for all parents' => [fn () => Exam::with(['student' => fn ($query) => $query->limit(1)]), 'student', 'its query has a limit or offset for all parents'],
    'unions' => [fn () => Exam::with(['student' => fn ($query) => $query->union(Student::query()->whereKey(1))]), 'student', 'its query uses unions'],
    'grouped' => [fn () => Exam::with(['student' => fn ($query) => $query->groupBy('students.id')]), 'student', 'its query is grouped'],
    'expression without alias' => [fn () => Student::with(['courses' => fn ($query) => $query->select(new Expression('courses.*'))]), 'courses', 'its query selects an expression without an alias'],
    'raw order' => [fn () => Classroom::with(['students' => fn ($query) => $query->orderByRaw('name desc')]), 'students', 'its query is ordered by a raw expression'],
    'custom query builder' => [fn () => EdgeStudent::with('customBuilderCourses'), 'customBuilderCourses', 'its query builder [Sineld\EagerJoin\Tests\Fixtures\Edge\CustomQueryBuilder] is not the default one'],
    'relation without query' => [fn () => EdgeStudent::with('lazyExams'), 'lazyExams', 'its relation did not run a query'],
    'parent attribute not selected' => [fn () => Classroom::select('name')->with('students'), 'students', 'its parent query does not select [id]'],
    'joins with *' => [fn () => Classroom::with(['students' => fn ($query) => $query->join('profiles', 'profiles.student_id', '=', 'students.id')]), 'students', 'its query joins other tables and selects *'],
    'another connection' => [fn () => EdgeStudent::with('otherConnectionProfile'), 'otherConnectionProfile', 'it uses another database connection'],
]);

it('explains a related query on an unknown table', function () {
    expect(fallbacks(fn () => Student::with(['courses' => fn ($query) => $query->select('missing.*')])))
        ->toBe(['courses' => 'its query selects [missing.*] but the columns of that table are unknown']);
});

it('falls back when a relation type is disabled', function () {
    config(['eager-join.relations.has_one' => false]);

    expect(sameAsStock(fn () => Student::with('profile')))->toHaveCount(2)
        ->and(Student::with('profile')->explainJoins())->toBe([
            'sql' => null,
            'joins' => [],
            'fallbacks' => ['profile' => 'the [has_one] relation type is disabled'],
        ]);
});

it('logs fallbacks when asked to', function () {
    Log::spy();
    config(['eager-join.log_fallbacks' => true]);

    Photo::with('imageable')->get();

    Log::shouldHaveReceived('debug')->with('eager-join: [imageable] is loaded with a separate query because its morph types are unknown; list them in morph_to.types or name them with morphWith() or constrain().');
});

it('stops at the configured depth', function () {
    config(['eager-join.to_many.max_depth' => 1]);

    expect(sameAsStock(fn () => School::with('classrooms.students')))->toHaveCount(2)
        ->and(fallbacks(fn () => School::with('classrooms.students')))->toBe(['classrooms.students' => 'it is nested deeper than to_many.max_depth']);
});

it('wraps the parent query only as configured', function () {
    config(['eager-join.parent_wrap' => 'never']);

    expect(fallbacks(fn () => Classroom::with('students')->limit(2)))
        ->toBe(['*' => 'the parent query has to be wrapped but parent_wrap is never']);

    config(['eager-join.parent_wrap' => 'always']);

    expect(sameAsStock(fn () => Student::with('profile')))->toHaveCount(1)
        ->and(Student::with('profile')->explainJoins()['sql'])->toContain('__ej_rn');
});

it('wraps grouped, distinct and aliased parent queries', function (Closure $query) {
    expect(sameAsStock($query))->toHaveCount(1)
        ->and($query()->explainJoins()['sql'])->toContain('__ej_rn');
})->with([
    'distinct' => [fn () => Student::query()->distinct()->with('profile')],
    'grouped' => [fn () => Student::query()->select('students.id', 'students.name')->groupBy('students.id', 'students.name')->with('profile')],
    'aliased' => [fn () => Student::query()->from('students as s')->select('s.*')->with('profile')],
]);

it('joins with expressions and aliases in the parent select', function () {
    expect(sameAsStock(fn () => Student::query()->select(new Expression("'x' as flag"), 'students.*')->with('profile')))->toHaveCount(1)
        ->and(sameAsStock(fn () => Student::query()->select('students.id as id', 'name')->with('profile')))->toHaveCount(1);
});

it('returns no models when the parent query finds none', function () {
    expect(sameAsStock(fn () => Student::with('profile')->where('id', '<', 0)))->toHaveCount(1);
});

it('orders by related columns that are not selected', function () {
    expect(sameAsStock(fn () => Classroom::with(['students' => fn ($query) => $query->select('id', 'classroom_id')->orderBy('name', 'desc')]), ordered: true))
        ->toHaveCount(1);
});

it('does not join a to-many relation that does not select its key', function () {
    expect(sameAsStock(fn () => Classroom::with('students:name,classroom_id')))->toHaveCount(2)
        ->and(fallbacks(fn () => Classroom::with('students:name,classroom_id')))->toBe(['students' => 'its query does not select the key of its model']);
});

it('joins a morph to under another relation', function () {
    expect(sameAsStock(fn () => Teacher::with('announcements.author')))->toHaveCount(1);
});

it('applies morph type constraints', function () {
    expect(sameAsStock(fn () => Announcement::with(['author' => fn (MorphTo $morphTo) => $morphTo->constrain([
        Teacher::class => fn ($query) => $query->where('name', '!=', 'Teacher 2'),
    ])])))->toHaveCount(1);
});

it('loads morph types that are not joined separately', function () {
    config(['eager-join.morph_to.types' => []]);

    expect(sameAsStock(fn () => Announcement::with(['author' => fn (MorphTo $morphTo) => $morphTo->morphWith([Teacher::class => []])])))
        ->toHaveCount(2);
});

it('uses a LEFT JOIN for a required column without a foreign key', function () {
    expect(sameAsStock(fn () => EdgeExam::with('scoreTwin')))->toHaveCount(1)
        ->and(EdgeExam::with('scoreTwin')->explainJoins()['joins'])->toBe(['scoreTwin' => 'left']);
});

it('accepts join types per relation', function () {
    $students = Student::with('profile')->joinEager(['profile' => 'inner'])->get();

    expect($students)->toHaveCount(Student::has('profile')->count())
        ->and(Student::with('profile')->joinEager(['profile' => 'inner'])->explainJoins()['joins'])->toBe(['profile' => 'inner']);

    Student::query()->joinEager(['profile' => 'right']);
})->throws(InvalidArgumentException::class, "The join type of [profile] must be inner, left or false, ['right'] given.");

it('inner joins withWhereHas only when a match is required', function (string $operator, int $count, string $type) {
    $query = fn () => Classroom::withWhereHas('students', null, $operator, $count);

    expect(sameAsStock($query))->toHaveCount(1)
        ->and($query()->explainJoins()['joins'])->toBe(['students' => $type]);
})->with([
    ['>', 0, 'inner'],
    ['<', 3, 'left'],
]);

it('narrows joined subqueries to the rows of their parents', function (Closure $query) {
    expect(sameAsStock($query))->toHaveCount(1)
        ->and($query()->explainJoins()['sql'])->toContain('in (select');
})->with([
    'filtered parent' => [fn () => Student::with('courses')->where('students.id', '<=', 5)],
    'paginated parent' => [fn () => Student::with('courses')->orderBy('id')->limit(3)->offset(2)],
    'filtered relation' => [fn () => Classroom::with(['students' => fn ($query) => $query->where('name', '!=', 'Student 3'), 'students.courses'])],
    'narrowed relation' => [fn () => Student::with('courses.students')->where('students.id', '<=', 5)],
    'one of many' => [fn () => Student::with('latestExam', 'firstExam')->where('students.id', '<=', 5)],
    'nested one of many' => [fn () => Classroom::with(['students' => fn ($query) => $query->where('name', '!=', 'Student 3'), 'students.latestExam'])],
]);

it('keeps inferred joins LEFT when inner join inference is off', function () {
    config(['eager-join.infer_inner_joins' => false]);

    expect(sameAsStock(fn () => Exam::with('student')))->toHaveCount(1)
        ->and(Exam::with('student')->explainJoins()['joins'])->toBe(['student' => 'left']);
});

it('only inner joins the first relation of a nested withWhereHas', function () {
    $query = fn () => Classroom::withWhereHas('students.courses', fn ($query) => $query->where('title', 'like', '%1%'));

    expect(sameAsStock($query))->toHaveCount(1)
        ->and($query()->explainJoins()['joins'])->toBe(['students' => 'inner', 'students.courses' => 'left']);
});

it('keeps parent rows repeated by a join of the parent query', function () {
    expect(sameAsStock(fn () => School::query()
        ->join('classrooms', 'classrooms.school_id', '=', 'schools.id')
        ->select('schools.*', 'classrooms.name as classroom_name')
        ->orderBy('classrooms.id')
        ->with('classrooms'), ordered: true))->toHaveCount(1);
});

it('keeps pivot rows of the same models with other pivot values apart', function () {
    DB::beginTransaction();

    try {
        DB::table('course_student')->insert(['course_id' => 1, 'student_id' => 1, 'grade' => 42.5]);
        DB::table('course_student')->insert(['course_id' => 1, 'student_id' => 1, 'grade' => 17.25]);

        expect(sameAsStock(fn () => Student::with('enrollments')->whereKey(1)))->toHaveCount(1);
    } finally {
        DB::rollBack();
    }
});

it('reads related rows of limited parents with ties in their order', function () {
    expect(sameAsStock(fn () => Student::with('courses')->orderBy('classroom_id')->orderByDesc('id')->limit(5)))->toHaveCount(1);
});

it('wraps a parent query that reads another table than its model', function () {
    expect(sameAsStock(fn () => ArchivedStudent::query()->from('students')->with('profile')))->toHaveCount(1)
        ->and(ArchivedStudent::query()->from('students')->with('profile')->explainJoins()['sql'])->toContain('__ej_rn');
});

it('does not join morph keys PostgreSQL cannot compare', function () {
    $this->useConnection('pgsql');
    config(['eager-join.morph_to.types' => [EdgeAnnouncement::class => ['authorByName' => [Teacher::class]]]]);

    expect(fallbacks(fn () => EdgeAnnouncement::with('authorByName')))->toBe([
        'authorByName' => 'its morph key [author_id] is int8, but the key of [Sineld\EagerJoin\Tests\Fixtures\School\Models\Teacher] is varchar',
    ]);
})->skip(fn () => ! in_array('pgsql', TestCase::connections(), true), 'needs PostgreSQL');

it('reads joined rows by name when statements are not reported', function () {
    $connection = DB::connection();
    $events = $connection->getEventDispatcher();
    $connection->unsetEventDispatcher();

    try {
        expect(sameAsStock(fn () => Student::query()->with('exams')))->toHaveCount(1);
    } finally {
        $connection->setEventDispatcher($events);
    }
});

it('reads joined rows by name when the parent selects a column twice', function () {
    expect(sameAsStock(fn () => Student::query()->select('students.*', 'students.name')->with('exams')))->toHaveCount(1);
});

it('numbers the rows of a limited parent query only when its order needs them', function (Closure $query, bool $numbered) {
    $queries = sameAsStock($query, ordered: true);

    expect($queries)->toHaveCount(1)
        ->and(str_contains($queries[0], 'row_number()'))->toBe($numbered);
})->with([
    'own columns' => [fn () => Student::query()->with('exams')->orderByDesc('students.name')->limit(5), false],
    'an expression' => [fn () => Student::query()->with('exams')->orderBy(new Expression('length(name)'))->limit(5), true],
]);

it('does not inner join withWhereHas when an or condition can match parents without a related row', function (Closure $query) {
    expect(sameAsStock($query))->toHaveCount(1)
        ->and($query()->explainJoins()['joins'])->toBe(['students' => 'left']);
})->with([
    'orWhere' => [fn () => Classroom::withWhereHas('students', fn ($query) => $query->where('name', 'like', '%5%'))->orWhere('capacity', '>', 0)],
    'orWhere on a model with a global scope' => [fn () => ActiveClassroom::withWhereHas('students', fn ($query) => $query->where('name', 'like', '%5%'))->orWhere('capacity', '>', 0)],
    'has count with orWhere' => [fn () => ActiveClassroom::withWhereHas('students', fn ($query) => $query->where('name', 'like', '%5%'), '>=', 2)->orWhere('capacity', '>', 0)],
]);

it('keeps the inner join of withWhereHas next to a group of or conditions', function (Closure $query) {
    expect(sameAsStock($query))->toHaveCount(1)
        ->and($query()->explainJoins()['joins'])->toBe(['students' => 'inner']);
})->with([
    'orWhere in a group' => [fn () => Classroom::withWhereHas('students', fn ($query) => $query->where('name', 'like', '%5%'))->where(fn ($query) => $query->where('capacity', '>', 0)->orWhere('name', 'x'))],
    'orWhere in a group on a model with a global scope' => [fn () => ActiveClassroom::withWhereHas('students', fn ($query) => $query->where('name', 'like', '%5%'))->where(fn ($query) => $query->where('capacity', '>', 0)->orWhere('name', 'x'))],
]);

it('does not inner join withWhereHas when a later with() changes its eager load', function () {
    $query = fn () => Classroom::withWhereHas('students')->with(['students' => fn ($query) => $query->where('name', 'no such student')]);

    expect(sameAsStock($query))->toHaveCount(1)
        ->and($query()->get())->not->toBeEmpty()
        ->and($query()->explainJoins()['joins'])->toBe(['students' => 'left']);
});

it('joins the eager loads of models whose table has no key column', function (string $model) {
    Schema::create('audit_entries', function (Blueprint $table) {
        $table->foreignId('student_id')->constrained();
        $table->string('message');
    });

    try {
        DB::table('audit_entries')->insert([['student_id' => 1, 'message' => 'a'], ['student_id' => 2, 'message' => 'b']]);

        expect(sameAsStock(fn () => $model::with('student')))->toHaveCount(1)
            ->and($model::with('student')->get())->toHaveCount(2)
            ->and($model::with('student')->explainJoins()['joins'])->toBe(['student' => 'inner']);
    } finally {
        Schema::drop('audit_entries');
        SchemaCache::forgetLocal();
    }
})->with([
    'default primary key' => [AuditEntry::class],
    'no primary key' => [KeylessAuditEntry::class],
]);
