<?php

use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Pins\PinHasher;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;

/*
| ADR 0013: until the back office has employee pages, an owner sets their
| own PIN from the command line, through the same SetPin action and audit.
*/

beforeEach(function () {
    $this->owner = User::factory()->create(['phone' => '+263772123456']);
    $this->business = createBusiness('Shop A', 'HRE1', $this->owner);
});

it('sets the owner\'s PIN in their only business', function () {
    $this->artisan('pos:set-pin', ['phone' => '0772123456', '--pin' => '4821'])
        ->expectsOutputToContain('PIN set')
        ->assertSuccessful();

    $membership = inBusiness($this->business, fn () => Membership::query()->sole());

    expect(app(PinHasher::class)->verify('4821', (string) $membership->pin_hash))->toBeTrue()
        ->and(app(TenantContext::class)->businessId())->toBeNull();
});

it('asks for the PIN without echoing it when not given', function () {
    $this->artisan('pos:set-pin', ['phone' => '0772123456'])
        ->expectsQuestion('New 4-digit PIN', '4821')
        ->assertSuccessful();
});

it('needs the business when the person has several', function () {
    $second = createBusiness('Shop B', 'BYO1', $this->owner);

    $this->artisan('pos:set-pin', ['phone' => '0772123456', '--pin' => '4821'])
        ->expectsOutputToContain('--business')
        ->assertFailed();

    $this->artisan('pos:set-pin', ['phone' => '0772123456', '--pin' => '4821', '--business' => $second->id])
        ->assertSuccessful();
});

it('refuses obvious PINs and unknown people', function (array $arguments, string $message) {
    $this->artisan('pos:set-pin', $arguments)
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'obvious PIN' => [['phone' => '0772123456', '--pin' => '1234'], 'too easy'],
    'unknown number' => [['phone' => '0779999999', '--pin' => '4821'], 'No account'],
]);
