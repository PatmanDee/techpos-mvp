<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * The operator making a console request (ADR 0015). The middleware has
 * already checked; this hides the console again if it ever had not.
 */
trait ActsAsOperator
{
    protected function operator(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->is_platform_operator, 404);

        return $user;
    }
}
