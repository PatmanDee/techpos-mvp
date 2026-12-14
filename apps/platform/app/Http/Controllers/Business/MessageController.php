<?php

namespace App\Http\Controllers\Business;

use App\Domain\Messaging\MessageUsage;
use App\Domain\Messaging\Models\BusinessMessage;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * NOT-05, ADR 0032 part 9: how many messages the business sent to
 * customers, per month, by kind and way.
 */
class MessageController extends Controller
{
    public function index(MessageUsage $usage): Response
    {
        Gate::authorize('viewAny', BusinessMessage::class);

        return Inertia::render('business/messages/index', [
            'this_month' => $usage->thisMonth(),
            'months' => $usage->months(),
        ]);
    }
}
