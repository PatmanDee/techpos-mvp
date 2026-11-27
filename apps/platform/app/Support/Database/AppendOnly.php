<?php

namespace App\Support\Database;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * For models on append-only tables (ADR 0004): refuses updates and deletes
 * in the application. A database trigger refuses them as well.
 *
 * @mixin Model
 */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(fn (Model $model) => throw new LogicException($model->getTable().' is append-only: write a reversing row instead.'));
        static::deleting(fn (Model $model) => throw new LogicException($model->getTable().' is append-only: write a reversing row instead.'));
    }
}
