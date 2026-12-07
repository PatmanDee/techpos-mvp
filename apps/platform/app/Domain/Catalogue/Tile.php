<?php

namespace App\Domain\Catalogue;

/**
 * A product's button on the till (PRD-15, ADR 0020): a colour from a fixed
 * palette (null for the plain tile) and a shape, or the product's first
 * image. The palette keys name Tailwind colours that read in light and
 * dark themes; the till maps them to its own styles.
 */
final class Tile
{
    /** @var list<string> */
    public const array COLOURS = ['slate', 'red', 'orange', 'amber', 'yellow', 'lime', 'green', 'teal', 'sky', 'blue', 'violet', 'pink'];

    /** @var list<string> */
    public const array SHAPES = ['square', 'round'];
}
