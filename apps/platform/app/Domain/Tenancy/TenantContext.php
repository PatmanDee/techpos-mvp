<?php

namespace App\Domain\Tenancy;

use Closure;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The business (and person) a request or job acts for (ADR 0003).
 *
 * Setting it does three things together: the Eloquent scope reads it, the
 * PostgreSQL session settings used by row-level security are set, and the
 * ids are added to the log context. Without a business, tenant queries
 * return nothing and tenant writes are refused: missing context fails closed.
 */
final class TenantContext
{
    private ?string $businessId = null;

    private ?string $userId = null;

    private bool $platformOperator = false;

    public function businessId(): ?string
    {
        return $this->businessId;
    }

    public function requireBusinessId(): string
    {
        return $this->businessId ?? throw CrossTenantAccess::missingContext();
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    public function setBusiness(string $businessId): void
    {
        $this->assertUuid($businessId);
        $this->businessId = $businessId;
        $this->applyToDatabase('app.business_id', $businessId);
        Context::add('business_id', $businessId);
    }

    public function setUser(?string $userId): void
    {
        if ($userId !== null) {
            $this->assertUuid($userId);
        }

        $this->userId = $userId;
        $this->applyToDatabase('app.user_id', $userId ?? '');

        $userId === null ? Context::forget('user_id') : Context::add('user_id', $userId);
    }

    /**
     * Lets a platform operator read every business (ADR 0015). Writes still
     * need the business itself to be the current one.
     */
    public function setPlatformOperator(bool $operator): void
    {
        $this->platformOperator = $operator;
        $this->applyToDatabase('app.platform_operator', $operator ? 'on' : '');
    }

    /**
     * Runs a read as a platform operator and puts the previous setting back,
     * for an operator's figure shown on a business page (ADR 0024).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function asPlatformOperator(Closure $callback): mixed
    {
        $previous = $this->platformOperator;
        $this->setPlatformOperator(true);

        try {
            return $callback();
        } finally {
            $this->setPlatformOperator($previous);
        }
    }

    public function forget(): void
    {
        $this->setPlatformOperator(false);
        $this->businessId = null;
        $this->applyToDatabase('app.business_id', '');
        Context::forget('business_id');
        $this->setUser(null);
    }

    /**
     * Runs a callback for another business and restores the previous context.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAs(string $businessId, Closure $callback): mixed
    {
        $previous = $this->businessId;
        $this->setBusiness($businessId);

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                $this->businessId = null;
                $this->applyToDatabase('app.business_id', '');
                Context::forget('business_id');
            } else {
                $this->setBusiness($previous);
            }
        }
    }

    private function applyToDatabase(string $setting, string $value): void
    {
        DB::select('select set_config(?, ?, false)', [$setting, $value]);
    }

    private function assertUuid(string $id): void
    {
        if (! Str::isUuid($id)) {
            throw CrossTenantAccess::invalidId($id);
        }
    }
}
