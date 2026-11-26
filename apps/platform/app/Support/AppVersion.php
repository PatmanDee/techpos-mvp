<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * A client app version in MAJOR.MINOR.PATCH form, compared numerically
 * (so 1.10.0 is newer than 1.9.0).
 */
final readonly class AppVersion
{
    private function __construct(
        public int $major,
        public int $minor,
        public int $patch,
    ) {}

    /**
     * The client platforms the API serves (config pos.app_versions.platforms).
     *
     * @return list<string>
     */
    public static function platforms(): array
    {
        $platforms = [];

        foreach (config()->array('pos.app_versions.platforms') as $platform) {
            if (is_string($platform)) {
                $platforms[] = $platform;
            }
        }

        return $platforms;
    }

    public static function isValid(string $version): bool
    {
        return preg_match('/^(0|[1-9]\d{0,5})\.(0|[1-9]\d{0,5})\.(0|[1-9]\d{0,5})$/D', $version) === 1;
    }

    public static function parse(string $version): self
    {
        if (! self::isValid($version)) {
            throw new InvalidArgumentException("Invalid app version [{$version}].");
        }

        [$major, $minor, $patch] = array_map(intval(...), explode('.', $version));

        return new self($major, $minor, $patch);
    }

    public function isOlderThan(self $other): bool
    {
        return [$this->major, $this->minor, $this->patch] < [$other->major, $other->minor, $other->patch];
    }
}
