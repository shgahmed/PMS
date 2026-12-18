<?php

namespace Modules\Core\Events;

use Modules\Core\Models\Approval;

/** Fired when the last completed step of a finished chain is undone (subject must go back to waiting). */
class ApprovalUnapproved
{
    public function __construct(public Approval $approval) {}
}
