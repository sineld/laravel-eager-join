<?php

namespace Sineld\EagerJoin\Tests\Fixtures\Edge;

/**
 * A model without a primary key.
 */
class KeylessAuditEntry extends AuditEntry
{
    protected $primaryKey = null;

    public $incrementing = false;
}
