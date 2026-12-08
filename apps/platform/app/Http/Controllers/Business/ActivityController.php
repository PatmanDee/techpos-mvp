<?php

namespace App\Http\Controllers\Business;

use App\Domain\Audit\ActivityFeed;
use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Models\Membership;
use App\Domain\Licensing\LicenceState;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Http\Pagination;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * LPV-03, ADR 0024: the Activity page, the business's audit log newest
 * first, 25 to a page, filtered by person, area and dates (days in Harare,
 * like the licence). Read only: entries are never changed.
 */
class ActivityController extends Controller
{
    public const int PER_PAGE = 25;

    public function index(Request $request, ActivityFeed $feed): Response
    {
        Gate::authorize('viewAny', AuditLogEntry::class);

        $person = $request->string('person')->value();
        $person = Str::isUuid($person) ? $person : null;
        $area = $request->string('area')->value();
        $area = array_key_exists($area, ActivityFeed::AREAS) ? $area : null;
        $from = self::day($request->string('from')->value());
        $to = self::day($request->string('to')->value());

        $query = AuditLogEntry::query()
            ->when($person !== null, fn ($query) => $query->where('actor_user_id', $person))
            ->when($area !== null, fn ($query) => ActivityFeed::inArea($query, (string) $area))
            ->when($from !== null, fn ($query) => $query->where('created_at', '>=', $from))
            ->when($to !== null, fn ($query) => $query->where('created_at', '<', $to?->addDay()))
            ->latest('created_at')
            ->latest('id');

        $page = Pagination::query($query, Pagination::perPage($request, self::PER_PAGE));

        return Inertia::render('business/activity', [
            'entries' => $feed->rows($page->getCollection()),
            'pagination' => Pagination::props($page),
            'filters' => [
                'person' => $person,
                'area' => $area,
                'from' => $from?->toDateString(),
                'to' => $to?->toDateString(),
            ],
            'people' => $this->people(),
            'areas' => array_keys(ActivityFeed::AREAS),
        ]);
    }

    /**
     * Everyone who has worked in the business, deactivated people too, by
     * name.
     *
     * @return list<array{id: string, name: string}>
     */
    private function people(): array
    {
        $ids = Membership::query()->pluck('user_id')->unique()->values();

        // People are global (not tenant data), so their names are read by id.
        return array_values(User::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $user): array => ['id' => (string) $user->id, 'name' => $user->name])
            ->all());
    }

    /**
     * The start of a Y-m-d day in Harare, or null for anything else.
     */
    private static function day(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return null;
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, LicenceState::timezone());

        return $day instanceof CarbonImmutable && $day->format('Y-m-d') === $value ? $day : null;
    }
}
