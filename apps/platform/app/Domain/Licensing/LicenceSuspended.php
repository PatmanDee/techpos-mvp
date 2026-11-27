<?php

namespace App\Domain\Licensing;

use App\Support\Http\HasProblemType;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The business's licence is suspended (ADR 0016): no sync token and no new
 * device. Uploads are still accepted, so no sale is ever lost.
 */
final class LicenceSuspended extends AccessDeniedHttpException implements HasProblemType
{
    public function __construct()
    {
        $message = trans('problems.licence_suspended');

        parent::__construct(is_string($message) ? $message : 'licence suspended');
    }

    public function problemType(): string
    {
        return 'licence-suspended';
    }

    public function problemTitle(): string
    {
        $title = trans('problems.licence_suspended_title');

        return is_string($title) ? $title : 'Licence suspended';
    }
}
