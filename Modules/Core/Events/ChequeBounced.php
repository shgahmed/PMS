<?php

namespace Modules\Core\Events;

use App\Models\User;
use Modules\Core\Models\Cheque;

/** A received cheque came back unpaid. Whoever created the money it stood for (rent, for instance) listens and takes it back. */
class ChequeBounced
{
    public function __construct(public readonly Cheque $cheque, public readonly User $by, public readonly ?string $reason = null) {}
}