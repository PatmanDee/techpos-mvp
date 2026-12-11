<?php

namespace App\Domain\Purchasing\Data;

/**
 * Lines of a receipt to reverse in full (ADR 0028). The id is the new
 * reversing receipt's, made by the form.
 */
final readonly class ReversalData
{
    /**
     * @param  list<string>  $lineIds
     */
    public function __construct(
        public string $id,
        public array $lineIds,
        public ?string $note,
    ) {}
}
