<?php

namespace Modules\Construction\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Construction\Models\HandoverLog;
use Modules\Construction\Models\Project;

class ProjectHandedOver
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Project $project,
        public readonly HandoverLog $log,
    ) {}
}
