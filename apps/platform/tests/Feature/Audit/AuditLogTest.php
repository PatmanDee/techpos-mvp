<?php

use App\Domain\Audit\Audit;
use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Tenancy\Models\Store;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

/*
| LPV-03, ADR 0004: the audit log is immutable. The database itself refuses
| updates and deletes, whatever the application does.
*/

beforeEach(function () {
    inBusiness(createBusiness());
    $this->entry = AuditLogEntry::query()->sole();
});

it('records the actor, subject, before and after values and the request id', function () {
    Context::add('request_id', 'req-123');
    $store = Store::query()->sole();

    $entry = app(Audit::class)->record('store.renamed', $store, ['name' => 'Main shop'], ['name' => 'Town branch']);

    expect($entry->fresh())
        ->action->toBe('store.renamed')
        ->subject_id->toBe($store->id)
        ->before->toBe(['name' => 'Main shop'])
        ->after->toBe(['name' => 'Town branch'])
        ->context->toMatchArray(['request_id' => 'req-123']);
});

it('refuses updates and deletes through the model', function (string $operation) {
    $operation === 'update' ? $this->entry->update(['action' => 'tampered']) : $this->entry->delete();
})->with(['update', 'delete'])->throws(LogicException::class);

it('refuses updates, deletes and truncation in the database itself', function (string $sql) {
    DB::transaction(fn () => DB::statement($sql, str_contains($sql, '?') ? [$this->entry->id] : []));
})->with([
    'update' => "update audit_log set action = 'tampered' where id = ?",
    'delete' => 'delete from audit_log where id = ?',
    'truncate' => 'truncate audit_log',
])->throws(QueryException::class, 'append-only');
