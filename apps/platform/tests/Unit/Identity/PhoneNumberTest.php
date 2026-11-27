<?php

use App\Domain\Identity\PhoneNumber;

/*
| ONB-01, ADR 0005: people are identified by phone number, stored in E.164.
| Zimbabwe is the default country; local formats are normalised.
*/

it('normalises Zimbabwean mobile numbers to E.164', function (string $input) {
    expect(PhoneNumber::parse($input)->e164)->toBe('+263772123456');
})->with([
    'local' => '0772123456',
    'local with spaces' => '077 212 3456',
    'local with dashes' => '077-212-3456',
    'international' => '+263772123456',
    'international with spaces' => '+263 77 212 3456',
    'with 00 prefix' => '00263772123456',
    'without plus' => '263772123456',
    'with brackets' => '(077) 212 3456',
]);

it('accepts every Zimbabwean mobile network prefix', function (string $input) {
    expect(PhoneNumber::parse($input)->e164)->toStartWith('+2637');
})->with(['0712345678', '0732345678', '0772345678', '0782345678']);

it('accepts foreign numbers in international format', function () {
    expect(PhoneNumber::parse('+27 82 123 4567')->e164)->toBe('+27821234567')
        ->and(PhoneNumber::parse('+267 71 234 567')->e164)->toBe('+26771234567');
});

it('rejects numbers that cannot receive WhatsApp or SMS', function (string $input) {
    PhoneNumber::parse($input);
})->with([
    'empty' => '',
    'letters' => '07721234ab',
    'too short local' => '077212345',
    'too long local' => '07721234567',
    'Zimbabwe landline' => '0242123456',
    'Zimbabwe number too short' => '+26377212345',
    'too short international' => '+2771234',
    'too long international' => '+1234567890123456',
    'plus in the middle' => '077+2123456',
    'trailing newline' => "0772123456\n",
])->throws(InvalidArgumentException::class);

it('compares by normalised value', function () {
    expect(PhoneNumber::parse('0772123456')->equals(PhoneNumber::parse('+263 77 212 3456')))->toBeTrue();
});

it('masks the middle of the number for display', function (string $input, string $masked) {
    expect(PhoneNumber::parse($input)->masked())->toBe($masked);
})->with([
    'Zimbabwe mobile' => ['0772123456', '+263******456'],
    'shortest international' => ['+27712345', '+277**345'],
]);

it('reports validity without throwing', function () {
    expect(PhoneNumber::isValid('0772123456'))->toBeTrue()
        ->and(PhoneNumber::isValid('hello'))->toBeFalse();
});
