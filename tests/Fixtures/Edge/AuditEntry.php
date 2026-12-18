<?php

namespace Sineld\EagerJoin\Tests\Fixtures\Edge;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Sineld\EagerJoin\Tests\Fixtures\School\Models\Student;

/**
 * A table without an id column, on a model that keeps the default primary key.
 */
class AuditEntry extends Model
{
    protected $table = 'audit_entries';

    public $timestamps = false;

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
