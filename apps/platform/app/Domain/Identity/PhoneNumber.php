<?php

namespace App\Domain\Identity;

use InvalidArgumentException;
use Stringable;

/**
 * A mobile phone number in E.164 form (+263772123456), the identity of every
 * person on the platform (ADR 0005). Zimbabwe is the default country.
 *
 * Zimbabwean numbers must be mobile (07x), because OTPs go by WhatsApp or
 * SMS. Foreign numbers are accepted in international form only.
 */
final readonly class PhoneNumber implements Stringable
{
    private const string ZIMBABWE = '263';

    private function __construct(public string $e164) {}

    public static function parse(string $input): self
    {
        if (preg_match('/^[0-9+() -]+$/D', $input) !== 1 || substr_count($input, '+') > 1
            || (str_contains($input, '+') && ! str_starts_with(trim($input), '+'))) {
            throw self::invalid($input);
        }

        $digits = preg_replace('/\D/', '', $input) ?? '';
        $international = str_starts_with(trim($input), '+');

        if (! $international && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $international = true;
        } elseif (! $international && str_starts_with($digits, '0')) {
            $digits = self::ZIMBABWE.substr($digits, 1);
            $international = true;
        } elseif (! $international && str_starts_with($digits, self::ZIMBABWE)) {
            $international = true;
        }

        if (! $international) {
            throw self::invalid($input);
        }

        if (str_starts_with($digits, self::ZIMBABWE)) {
            // Zimbabwe mobile: 7 + network digit + 7 digits (071, 073, 077, 078...).
            if (preg_match('/^2637[1-9]\d{7}$/D', $digits) !== 1) {
                throw self::invalid($input);
            }
        } elseif (preg_match('/^[1-9]\d{7,14}$/D', $digits) !== 1) {
            throw self::invalid($input);
        }

        return new self('+'.$digits);
    }

    public static function isValid(string $input): bool
    {
        try {
            self::parse($input);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function equals(self $other): bool
    {
        return $this->e164 === $other->e164;
    }

    /**
     * For showing where a code was sent without printing the whole number:
     * +263******456. The shortest valid number still hides two digits.
     */
    public function masked(): string
    {
        return substr($this->e164, 0, 4).str_repeat('*', strlen($this->e164) - 7).substr($this->e164, -3);
    }

    public function __toString(): string
    {
        return $this->e164;
    }

    private static function invalid(string $input): InvalidArgumentException
    {
        return new InvalidArgumentException("[{$input}] is not a valid mobile number.");
    }
}
