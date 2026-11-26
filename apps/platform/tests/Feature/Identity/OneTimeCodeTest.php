<?php

use App\Domain\Identity\OneTimeCodes\IssueOneTimeCode;
use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\OneTimeCodes\TooManyCodeRequests;
use App\Domain\Identity\OneTimeCodes\VerifyOneTimeCode;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Messaging\Contracts\SendsOneTimeCodes;
use App\Domain\Messaging\Fakes\FakeOneTimeCodeSender;
use Illuminate\Support\Facades\DB;

/*
| ADR 0005: OTPs by WhatsApp (SMS fallback) for sign-up, password reset and
| new devices only. Codes are stored hashed, expire, allow few attempts and
| are rate-limited per phone number.
*/

beforeEach(function () {
    $this->sender = new FakeOneTimeCodeSender;
    app()->instance(SendsOneTimeCodes::class, $this->sender);
    $this->phone = PhoneNumber::parse('0772123456');
    $this->purpose = OneTimeCodePurpose::NewDevice;
});

function issue(): void
{
    app(IssueOneTimeCode::class)->handle(test()->phone, test()->purpose);
}

function verify(string $code): bool
{
    return app(VerifyOneTimeCode::class)->handle(test()->phone, test()->purpose, $code);
}

it('sends a 6-digit code and accepts it once', function () {
    issue();
    $code = $this->sender->lastCodeFor($this->phone);

    expect($code)->toMatch('/^\d{6}$/')
        ->and(verify($code))->toBeTrue()
        ->and(verify($code))->toBeFalse();
});

it('stores only a hash of the code', function () {
    issue();

    expect(json_encode(DB::table('one_time_codes')->get()))->not->toContain($this->sender->lastCodeFor($this->phone));
});

it('rejects a wrong code, an expired code and a code for another purpose', function () {
    issue();
    $code = $this->sender->lastCodeFor($this->phone);

    expect(verify('000000'))->toBeFalse()
        ->and(app(VerifyOneTimeCode::class)->handle($this->phone, OneTimeCodePurpose::PasswordReset, $code))->toBeFalse();

    $this->travel(11)->minutes();

    expect(verify($code))->toBeFalse();
});

it('locks a code after 5 wrong attempts', function () {
    issue();
    $code = $this->sender->lastCodeFor($this->phone);

    foreach (range(1, 5) as $n) {
        verify('000000');
    }

    expect(verify($code))->toBeFalse();
});

it('invalidates the previous code when a new one is sent', function () {
    issue();
    $first = $this->sender->lastCodeFor($this->phone);
    issue();

    expect(verify($first))->toBe($first === $this->sender->lastCodeFor($this->phone));
});

it('allows at most 3 codes per phone and purpose in 10 minutes', function () {
    issue();
    issue();
    issue();
    issue();
})->throws(TooManyCodeRequests::class);
