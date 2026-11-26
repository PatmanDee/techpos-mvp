<?php

namespace App\Domain\Identity\OneTimeCodes;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A hashed one-time code. Not tenant data: it belongs to a phone number.
 *
 * @property string $id
 * @property string $phone
 * @property OneTimeCodePurpose $purpose
 * @property string $code_hash
 * @property int $attempts
 * @property Carbon $expires_at
 * @property Carbon|null $consumed_at
 * @property Carbon $created_at
 */
class OneTimeCode extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['phone', 'purpose', 'code_hash', 'expires_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purpose' => OneTimeCodePurpose::class,
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
