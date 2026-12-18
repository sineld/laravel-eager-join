<?php

namespace Sineld\EagerJoin\Tests\Fixtures\Edge;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\Classroom;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\Student;

/**
 * A model with a global scope: Laravel groups the conditions of a query with an "or" when it applies the scope.
 */
class ActiveClassroom extends Classroom
{
    protected $table = 'classrooms';

    protected static function booted(): void
    {
        static::addGlobalScope('active', fn (Builder $query) => $query->where('capacity', '>', 0));
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class, 'classroom_id');
    }
}
