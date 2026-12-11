<?php

namespace App\Domain\Stock;

use App\Domain\Identity\Models\Membership;
use App\Models\User;

/**
 * Names for the people on stock pages, by membership id: the name the till
 * shows, else the person's name. One query for memberships and one for
 * people. Reads the current business.
 */
final class StockPeople
{
    /**
     * Ids as plucked from rows; anything but a string (no one) is skipped.
     *
     * @param  iterable<mixed>  $membershipIds
     * @return array<string, string>
     */
    public static function names(iterable $membershipIds): array
    {
        $ids = [];

        foreach ($membershipIds as $id) {
            if (is_string($id)) {
                $ids[$id] = true;
            }
        }

        if ($ids === []) {
            return [];
        }

        $memberships = Membership::query()->whereIn('id', array_keys($ids))->get(['id', 'user_id', 'display_name']);
        // People are global (not tenant data), so their names are read by id.
        $people = User::query()->whereIn('id', $memberships->pluck('user_id')->unique()->values())->pluck('name', 'id');
        $names = [];

        foreach ($memberships as $membership) {
            $name = $membership->display_name ?? $people->get($membership->user_id);
            $names[$membership->id] = is_string($name) ? $name : '';
        }

        return $names;
    }

    /**
     * Everyone in the business, deactivated people too, by name, for a
     * "person" filter.
     *
     * @return list<array{id: string, name: string}>
     */
    public static function everyone(): array
    {
        $names = self::names(Membership::query()->pluck('id')->all());
        asort($names);
        $list = [];

        foreach ($names as $id => $name) {
            $list[] = ['id' => (string) $id, 'name' => $name];
        }

        return $list;
    }
}
