<?php

use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Messaging\Contracts\SendsBusinessMessages;
use App\Domain\Messaging\Fakes\FakeBusinessMessageSender;
use App\Domain\Messaging\Models\BusinessMessage;
use App\Domain\Messaging\WalletBalanceMessage;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Wallet\Actions\AdjustWallet;
use App\Models\User;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Stage 6 slice 2c, ADR 0032 part 9 (NOT-01, NOT-05, WAL-04): messages to a
| customer go through SendsBusinessMessages. Until a WhatsApp provider is
| chosen, the bound sender hands back a wa.me link that opens the message
| in the business's own WhatsApp. Every message is logged per business,
| with no phone number and no text, and counted on the Messages page. Only
| a customer who agreed to messages (CUS-02) can be sent one.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    $this->rudo = messageCustomer('Rudo Chikwanha', '+263772123456', messages: true);
    app(TenantContext::class)->forget();
    $this->actingAs($this->owner);
});

/**
 * A customer; with no phone, as a till's duplicate is kept once merged
 * (ADR 0031), since the back office always takes one.
 */
function messageCustomer(string $name, ?string $phone, bool $messages): Customer
{
    $customer = inBusiness(test()->business, function () use ($name, $phone, $messages): Customer {
        $customer = app(ManageCustomers::class)->create(new CustomerData($name, $phone ?? '+263779999999'), $messages, null);

        if ($phone === null) {
            DB::table('customers')->where('id', $customer->id)->update(['phone' => null]);
            $customer->refresh();
        }

        return $customer;
    });
    app(TenantContext::class)->forget();

    return $customer;
}

function messageCredit(Customer $customer, int $minor, string $currency = 'USD'): void
{
    inBusiness(test()->business, fn () => app(AdjustWallet::class)->handle(
        $customer,
        Money::ofMinor($minor, $currency),
        'Opening balance',
        test()->ownerMembership->id,
        (string) Str::uuid7(),
    ));
    app(TenantContext::class)->forget();
}

/**
 * The wa.me link the page opens after sending (flashed, ADR 0032 part 9).
 */
function sentLink(TestResponse $response): ?string
{
    $response->assertRedirect();
    $flash = app('session.store')->get(SessionKey::FLASH_DATA, []);
    $link = is_array($flash) ? ($flash['whatsapp'] ?? null) : null;

    return is_string($link) ? $link : null;
}

function sendBalance(Customer $customer, ?string $key = null): TestResponse
{
    return test()->post(route('business.customers.messages.wallet', $customer), [
        'key' => $key ?? (string) Str::uuid7(),
    ]);
}

/**
 * @return list<array<string, mixed>>
 */
function messageLog(): array
{
    $rows = inBusiness(test()->business, fn () => BusinessMessage::query()->orderBy('occurred_at')->orderBy('id')->get()
        ->map(fn (BusinessMessage $m): array => [
            'customer_id' => $m->customer_id,
            'kind' => $m->kind->value,
            'channel' => $m->channel->value,
            'status' => $m->status->value,
            'sale_id' => $m->sale_id,
        ])->all());
    app(TenantContext::class)->forget();

    return array_values($rows);
}

describe('sending a balance from the back office', function () {
    it('hands back a wa.me link with the balance and logs the message', function () {
        messageCredit($this->rudo, 500);
        messageCredit($this->rudo, 1050, 'ZWG');

        $response = sendBalance($this->rudo)->assertRedirect(route('business.customers.show', $this->rudo));

        $link = sentLink($response);
        expect($link)->toBeString()
            ->and($link)->toStartWith('https://wa.me/263772123456?text=')
            ->and(rawurldecode(Str::after($link, 'text=')))
            ->toBe('Hello Rudo Chikwanha. Your store credit at Mbare Hardware is USD 5.00 and ZWG 10.50.');

        expect(messageLog())->toBe([[
            'customer_id' => $this->rudo->id,
            'kind' => 'wallet_balance',
            'channel' => 'wa_link',
            'status' => 'handed_over',
            'sale_id' => null,
        ]]);
    });

    it('sends through whichever sender is bound', function () {
        $fake = new FakeBusinessMessageSender;
        app()->instance(SendsBusinessMessages::class, $fake);
        messageCredit($this->rudo, 500);

        sendBalance($this->rudo)->assertRedirect();

        expect($fake->sent)->toHaveCount(1)
            ->and($fake->sent[0]->to)->toBe('+263772123456')
            ->and($fake->sent[0]->text)->toContain('USD 5.00')
            ->and(messageLog()[0]['channel'])->toBe('whatsapp')
            ->and(messageLog()[0]['status'])->toBe('sent');
    });

    it('logs one message for one key', function () {
        messageCredit($this->rudo, 500);
        $key = (string) Str::uuid7();

        sendBalance($this->rudo, $key)->assertRedirect();
        sendBalance($this->rudo, $key)->assertRedirect();

        expect(messageLog())->toHaveCount(1);
    });

    it('says when the customer holds no store credit', function () {
        $link = sentLink(sendBalance($this->rudo));
        expect(rawurldecode(Str::after((string) $link, 'text=')))
            ->toBe('Hello Rudo Chikwanha. You have no store credit at Mbare Hardware.');
    });

    it('includes the store credit of a customer merged into them', function () {
        $merged = messageCustomer('Rudo C', null, messages: false);
        inBusiness($this->business, fn () => DB::table('customers')->where('id', $merged->id)->update(['merged_into_id' => $this->rudo->id]));
        app(TenantContext::class)->forget();
        messageCredit($this->rudo, 200);
        messageCredit($merged, 300);

        $link = sentLink(sendBalance($this->rudo));
        expect(rawurldecode(Str::after((string) $link, 'text=')))
            ->toBe('Hello Rudo Chikwanha. Your store credit at Mbare Hardware is USD 5.00.');
    });

    it('lists three currencies as a sentence', function () {
        $text = inBusiness($this->business, fn () => app(WalletBalanceMessage::class)->text(
            $this->rudo,
            Business::query()->findOrFail($this->business->id),
            [Money::ofMinor(500, 'USD'), Money::ofMinor(0, 'ZAR'), Money::ofMinor(1050, 'ZWG'), Money::ofMinor(300, 'EUR')],
        ));

        expect($text)->toBe('Hello Rudo Chikwanha. Your store credit at Mbare Hardware is USD 5.00, ZWG 10.50 and EUR 3.00.');
    });

    it('refuses a customer who did not agree to messages, or has no number', function (string $who) {
        $customer = $who === 'no consent'
            ? messageCustomer('Tapiwa', '+263773000111', messages: false)
            : messageCustomer('Tapiwa', null, messages: true);

        sendBalance($customer)->assertSessionHasErrors('key');

        expect(messageLog())->toBe([]);
    })->with(['no consent', 'no number']);

    it('is for those who manage customers', function () {
        $this->actingAs(stockPerson($this->business, [Permission::ViewReports], 'Reader'));
        sendBalance($this->rudo)->assertForbidden();
    });

    it('offers sending on the customer page only with consent and a number', function () {
        $this->get(route('business.customers.show', $this->rudo))
            ->assertInertia(fn (Assert $page) => $page->where('wallet.can_message', true));

        $silent = messageCustomer('Tapiwa', '+263773000111', messages: false);
        $this->get(route('business.customers.show', $silent))
            ->assertInertia(fn (Assert $page) => $page->where('wallet.can_message', false));
    });
});

describe('messages from a till', function () {
    beforeEach(function () {
        [$this->device, $this->token] = syncDevice($this->business);
        $this->saleId = (string) Str::uuid7();
    });

    function tillMessage(array $data = [], string $at = '2026-12-10T10:00:00+02:00'): array
    {
        return [
            'op' => 'PUT',
            'table' => 'business_messages',
            'id' => $data['id'] ?? (string) Str::uuid7(),
            'data' => array_merge([
                'customer_id' => test()->rudo->id,
                'kind' => 'receipt',
                'channel' => 'wa_link',
                'sale_id' => test()->saleId,
                'membership_id' => test()->ownerMembership->id,
            ], $data),
            'idempotency_key' => (string) Str::uuid7(),
            'device_ts' => $at,
        ];
    }

    it('logs a receipt the till handed to WhatsApp', function () {
        upload([tillMessage()])->assertOk()->assertJsonCount(1, 'acked');

        expect(messageLog())->toBe([[
            'customer_id' => $this->rudo->id,
            'kind' => 'receipt',
            'channel' => 'wa_link',
            'status' => 'handed_over',
            'sale_id' => $this->saleId,
        ]]);

        $row = inBusiness($this->business, fn () => BusinessMessage::query()->sole());
        expect($row->device_id)->toBe($this->device->id)
            ->and($row->store_id)->toBe($this->device->store_id)
            ->and($row->occurred_at->equalTo(CarbonImmutable::parse('2026-12-10T08:00:00Z')))->toBeTrue();
    });

    it('keeps a message for a customer the server has not got yet', function () {
        upload([tillMessage(['customer_id' => (string) Str::uuid7()])])->assertOk()->assertJsonCount(1, 'acked');

        expect(messageLog())->toHaveCount(1);
    });

    it('refuses a kind or channel it does not know', function (array $data) {
        upload([tillMessage($data)])->assertOk()->assertJsonCount(0, 'acked');

        expect(messageLog())->toBe([]);
    })->with([
        'kind' => [['kind' => 'marketing']],
        'channel' => [['channel' => 'pigeon']],
    ]);

    it('stores no phone number and no text', function () {
        expect(Schema::getColumnListing('business_messages'))
            ->not->toContain('phone')
            ->not->toContain('text')
            ->not->toContain('body');
    });
});

describe('the log', function () {
    it('never changes or deletes a message', function (string $sql) {
        messageCredit($this->rudo, 500);
        sendBalance($this->rudo);
        inBusiness($this->business);

        DB::transaction(fn () => DB::statement($sql));
    })->with([
        'update' => ["update business_messages set kind = 'receipt'"],
        'delete' => ['delete from business_messages'],
    ])->throws(QueryException::class);

    it('refuses a raw message in another business', function () {
        $other = createBusiness('Shop B', 'BYO1', User::factory()->withTwoFactor()->create());
        inBusiness($this->business);

        DB::transaction(fn () => DB::insert(
            "insert into business_messages (id, business_id, customer_id, kind, channel, status, occurred_at)
             values (gen_random_uuid(), ?, ?, 'receipt', 'wa_link', 'handed_over', now())",
            [$other->id, $this->rudo->id],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('does not show one business\'s messages to another', function () {
        sendBalance($this->rudo);
        $other = createBusiness('Shop B', 'BYO1', User::factory()->withTwoFactor()->create());

        expect(inBusiness($other, fn () => BusinessMessage::query()->count()))->toBe(0);
    });
});

describe('the messages page (NOT-05)', function () {
    it('counts messages per month by kind and way', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00+02:00'));
        sendBalance($this->rudo);
        $this->travelTo(CarbonImmutable::parse('2026-12-10T10:00:00+02:00'));
        sendBalance($this->rudo);
        sendBalance($this->rudo);

        $this->get(route('business.messages.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('business/messages/index')
                ->where('this_month', 2)
                ->where('months', [
                    ['month' => '2026-12', 'kind' => 'wallet_balance', 'channel' => 'wa_link', 'count' => 2],
                    ['month' => '2026-11', 'kind' => 'wallet_balance', 'channel' => 'wa_link', 'count' => 1],
                ]));
    });

    it('is for those who see reports', function () {
        $this->actingAs(stockPerson($this->business, [Permission::ManageCustomers], 'Keeper'));
        $this->get(route('business.messages.index'))->assertForbidden();
    });
});
