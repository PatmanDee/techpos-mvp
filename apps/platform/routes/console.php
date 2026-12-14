<?php

// Scheduled tasks are registered here (Laravel scheduler).

use Illuminate\Support\Facades\Schedule;

// ADR 0022: uploaded product files not imported within a week are deleted.
Schedule::command('catalogue:prune-imports')->dailyAt('02:30');

// ADR 0030: open tickets paid or deleted more than seven days ago leave the tills.
Schedule::command('tickets:archive')->dailyAt('02:45');
