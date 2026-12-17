<?php

namespace Modules\Core\Events;

use Modules\Core\Models\Approval;

/** A person approved or rejected a request. Whoever owns the subject reacts to it. */
class ApprovalDecided
{
    public function __construct(public readonly Approval $approval) {}
}
