<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Business;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ONB-02: the owner edits the business details after onboarding: name,
| trading name, address, type, VAT registration, TIN and VAT number. The
| same TIN and VAT checks as onboarding (ADR 0011). Every change is audited.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware (Pvt) Ltd', 'MBR1', $this->owner);
    // A business that sells may turn VAT on only with Fiscal (ADR 0016).
    setLicence($this->business, ['add_ons' => ['fiscal']]);
    $this->actingAs($this->owner);
});

function details(array $overrides = []): array
{
    return array_merge([
        'name' => 'Mbare Hardware (Pvt) Ltd',
        'trading_name' => 'Mbare Hardware',
        'address' => '12 Ardbennie Road, Mbare, Harare',
        'business_type' => 'hardware',
        'vat_registered' => false,
    ], $overrides);
}

it('shows the business details form', function () {
    $this->get(route('business.details.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('business/details')
            ->where('business.name', 'Mbare Hardware (Pvt) Ltd')
            ->where('business.business_type', 'general')
            ->where('business.vat_registered', false)
            ->where('business.base_currency', 'USD')
            ->has('businessTypes', 7)
            ->where('tinDigits', 10)
            ->where('vatNumberDigits', 9));
});

it('saves the details and audits what changed', function () {
    $this->put(route('business.details.update'), details([
        'vat_registered' => true,
        'tin' => '200 123-4567',
        'vat_number' => '22-012-3456',
    ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('business.details.edit'));

    $business = inBusiness($this->business, fn () => Business::query()->sole());

    expect($business)
        ->trading_name->toBe('Mbare Hardware')
        ->address->toBe('12 Ardbennie Road, Mbare, Harare')
        ->business_type->value->toBe('hardware')
        ->vat_registered->toBeTrue()
        ->tin->toBe('2001234567')
        ->vat_number->toBe('220123456');

    $entry = inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'business.updated')->sole());

    expect($entry->actor_user_id)->toBe($this->owner->id)
        ->and($entry->before)->toEqual([
            'trading_name' => null, 'address' => null, 'business_type' => 'general',
            'vat_registered' => false, 'tin' => null, 'vat_number' => null,
        ])
        ->and($entry->after)->toEqual([
            'trading_name' => 'Mbare Hardware', 'address' => '12 Ardbennie Road, Mbare, Harare', 'business_type' => 'hardware',
            'vat_registered' => true, 'tin' => '2001234567', 'vat_number' => '220123456',
        ]);
});

it('clears the TIN and VAT number when the business is no longer VAT-registered', function () {
    $this->put(route('business.details.update'), details(['vat_registered' => true, 'tin' => '2001234567', 'vat_number' => '220123456']));
    $this->put(route('business.details.update'), details(['vat_registered' => false, 'tin' => '2001234567', 'vat_number' => '220123456']))
        ->assertSessionHasNoErrors();

    $business = inBusiness($this->business, fn () => Business::query()->sole());

    expect($business->tin)->toBeNull()->and($business->vat_number)->toBeNull();
});

it('does not audit a save that changes nothing', function () {
    $this->put(route('business.details.update'), details(['trading_name' => null, 'address' => null, 'business_type' => 'general']))
        ->assertSessionHasNoErrors();

    expect(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'business.updated')->count()))->toBe(0);
});

it('checks the TIN and VAT number like onboarding does', function (array $input, array $errors) {
    $this->put(route('business.details.update'), details($input))->assertSessionHasErrors($errors);
})->with([
    'TIN too short' => [['vat_registered' => true, 'tin' => '12345', 'vat_number' => '220123456'], ['tin']],
    'VAT number not digits' => [['vat_registered' => true, 'tin' => '2001234567', 'vat_number' => 'abc'], ['vat_number']],
    'missing both' => [['vat_registered' => true], ['tin', 'vat_number']],
    'no name' => [['name' => ''], ['name']],
    'unknown type' => [['business_type' => 'casino'], ['business_type']],
]);

it('is only for people who manage settings', function () {
    $manager = User::factory()->create();
    addMember($this->business, $manager, SystemRole::Manager);

    $this->actingAs($manager)->get(route('business.details.edit'))->assertForbidden();
    $this->actingAs($manager)->put(route('business.details.update'), details())->assertForbidden();
});
