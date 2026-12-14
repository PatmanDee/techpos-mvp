<?php

namespace App\Domain\Tickets\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleFlag;
use App\Domain\Sales\SaleFlagReason;
use App\Domain\Sync\UploadRefusal;
use App\Domain\Tickets\Models\OpenTicket;
use App\Domain\Tickets\Models\OpenTicketVersion;
use App\Domain\Tickets\TicketFlag;
use App\Domain\Tickets\TicketStatus;
use App\Domain\Tickets\TicketVersionKind;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Stores what a till uploads about an open ticket (TKT-01, TKT-02, ADR 0030,
 * ADR 0006): the ticket once, then each version. Never refuses a version
 * for what it says, only for a ticket the business does not have:
 *
 * - The first version that pays or deletes an open ticket closes it. Any
 *   version that arrives after that is stored and flagged ticket_closed; a
 *   sale that pays a closed ticket stands, flagged the same way.
 * - A save made from a version another save was already made from (two
 *   tills, offline) is stored and flagged ticket_two_tills. The tills show
 *   the newest by device time and offer the other.
 * - A deletion needs someone who may void, the person or an approver,
 *   unless the ticket is empty or the person saved it alone in the last ten
 *   minutes (EMP-05). Without one it is flagged ticket_approval_missing.
 *   Every deletion of an open ticket is audited (LPV-01, LPV-03).
 */
final readonly class RecordTicket
{
    /** Minutes in which the cashier who saved a ticket may delete it alone. */
    public const int OWN_DELETE_MINUTES = 10;

    public function __construct(private Audit $audit) {}

    /**
     * @param  array<string, mixed>  $data  Validated: number, created_by_membership_id.
     * @return list<string>
     */
    public function ticket(Device $device, string $id, array $data, CarbonImmutable $at): array
    {
        $createdBy = self::uuidOrNull($data['created_by_membership_id'] ?? null);

        $ticket = new OpenTicket;
        $ticket->forceFill([
            'id' => $id,
            'store_id' => $device->store_id,
            'device_id' => $device->id,
            'number' => is_int($data['number'] ?? null) ? $data['number'] : 0,
            'created_by_membership_id' => $createdBy !== null && Membership::query()->whereKey($createdBy)->exists() ? $createdBy : null,
            'device_created_at' => $at,
            'status' => TicketStatus::Open,
        ])->save();

        return [];
    }

    /**
     * @param  array<string, mixed>  $data  Validated fields; cart as the till sent it.
     * @return list<string>|UploadRefusal
     */
    public function version(Device $device, string $id, array $data, CarbonImmutable $at): array|UploadRefusal
    {
        $ticket = OpenTicket::query()->whereKey(self::string($data['ticket_id'] ?? null))->lockForUpdate()->first();

        if ($ticket === null) {
            return UploadRefusal::UnknownTicket;
        }

        $kind = TicketVersionKind::from(self::string($data['kind'] ?? null));
        $basedOn = self::uuidOrNull($data['based_on_id'] ?? null);
        $membershipId = self::uuidOrNull($data['membership_id'] ?? null);
        $approverId = self::uuidOrNull($data['approved_by_membership_id'] ?? null);
        $wasOpen = $ticket->status === TicketStatus::Open;

        $flag = match (true) {
            ! $wasOpen => TicketFlag::Closed,
            $kind === TicketVersionKind::Save && $this->savedFromBefore($ticket, $basedOn) => TicketFlag::TwoTills,
            $kind === TicketVersionKind::Deleted && ! $this->mayDelete($ticket, $membershipId, $approverId, $at) => TicketFlag::ApprovalMissing,
            default => null,
        };

        $version = new OpenTicketVersion;
        $version->forceFill([
            'id' => $id,
            'ticket_id' => $ticket->id,
            'kind' => $kind,
            'based_on_id' => $basedOn,
            'device_id' => $device->id,
            'device_name' => Str::limit($device->name, 100, ''),
            'membership_id' => $membershipId,
            'approved_by_membership_id' => $approverId,
            'name' => is_string($data['name'] ?? null) && trim($data['name']) !== '' ? trim($data['name']) : null,
            'currency' => is_string($data['currency'] ?? null) ? $data['currency'] : null,
            'cart' => is_array($data['cart'] ?? null) ? $data['cart'] : null,
            'total_minor' => is_int($data['total_minor'] ?? null) ? $data['total_minor'] : null,
            'sale_id' => self::uuidOrNull($data['sale_id'] ?? null),
            'reason' => is_string($data['reason'] ?? null) ? $data['reason'] : null,
            'flag' => $flag?->value,
            'occurred_at' => $at,
        ])->save();

        if ($kind === TicketVersionKind::Paid && $flag === TicketFlag::Closed && $version->sale_id !== null
            && Sale::query()->whereKey($version->sale_id)->exists()) {
            SaleFlag::query()->create([
                'sale_id' => $version->sale_id,
                'reason' => SaleFlagReason::TicketClosed->value,
                'details' => ['ticket_id' => $ticket->id, 'status' => $ticket->status->value],
            ]);
        }

        if ($wasOpen && $kind->closes()) {
            if ($kind === TicketVersionKind::Deleted) {
                $this->auditDeletion($ticket, $version);
            }

            $ticket->forceFill([
                'status' => $kind === TicketVersionKind::Paid ? TicketStatus::Paid : TicketStatus::Deleted,
                'closed_at' => $at,
            ])->save();
        }

        if ($flag !== null) {
            Log::notice('sync.ticket_flagged', ['ticket_id' => $ticket->id, 'version_id' => $id, 'reason' => $flag->value]);
        }

        return $flag === null ? [] : [$flag->value];
    }

    /** Whether another save was already made from the same version. */
    private function savedFromBefore(OpenTicket $ticket, ?string $basedOn): bool
    {
        return OpenTicketVersion::query()
            ->where('ticket_id', $ticket->id)
            ->where('kind', TicketVersionKind::Save)
            ->when($basedOn === null, fn ($q) => $q->whereNull('based_on_id'), fn ($q) => $q->where('based_on_id', $basedOn))
            ->exists();
    }

    /**
     * EMP-05, mirrored by the till's deleteNeedsApproval: an empty ticket, or
     * one the person saved alone within ten minutes, needs nobody; otherwise
     * the person or the approver may void (an approver also gives approvals).
     */
    private function mayDelete(OpenTicket $ticket, ?string $membershipId, ?string $approverId, CarbonImmutable $at): bool
    {
        $latest = $this->latestSave($ticket);

        if ($latest === null || self::lineCount($latest) === 0) {
            return true;
        }

        if ($membershipId !== null
            && $ticket->created_by_membership_id === $membershipId
            && $latest->membership_id === $membershipId
            && $at->lessThanOrEqualTo(CarbonImmutable::instance($ticket->device_created_at)->addMinutes(self::OWN_DELETE_MINUTES))) {
            return true;
        }

        $person = $membershipId === null ? null : Membership::query()->with('role')->find($membershipId);

        if ($person !== null && $person->can(Permission::VoidSale)) {
            return true;
        }

        $approver = $approverId === null ? null : Membership::query()->with('role')->find($approverId);

        return $approver !== null && $approver->can(Permission::VoidSale) && $approver->can(Permission::ApproveOverrides);
    }

    private function auditDeletion(OpenTicket $ticket, OpenTicketVersion $version): void
    {
        $latest = $this->latestSave($ticket);

        $this->audit->record('ticket.deleted', $ticket, after: [
            'number' => $ticket->number,
            'name' => $latest?->name,
            'total' => $latest !== null && $latest->total_minor !== null && $latest->currency !== null
                ? (string) Money::ofMinor($latest->total_minor, $latest->currency)
                : null,
            'lines' => $latest === null ? 0 : self::lineCount($latest),
            'reason' => $version->reason,
            'cashier' => $this->name($version->membership_id),
            'approver' => $this->name($version->approved_by_membership_id),
        ]);
    }

    /** The newest save by device time: what the tills show. */
    private function latestSave(OpenTicket $ticket): ?OpenTicketVersion
    {
        return OpenTicketVersion::query()
            ->where('ticket_id', $ticket->id)
            ->where('kind', TicketVersionKind::Save)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first();
    }

    private static function lineCount(OpenTicketVersion $version): int
    {
        $lines = $version->cart['lines'] ?? null;

        return is_array($lines) ? count($lines) : 0;
    }

    private function name(?string $membershipId): ?string
    {
        if ($membershipId === null) {
            return null;
        }

        $name = Membership::query()->whereKey($membershipId)->value('display_name');

        return is_string($name) ? $name : null;
    }

    private static function uuidOrNull(mixed $value): ?string
    {
        return is_string($value) && Str::isUuid($value) ? $value : null;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
