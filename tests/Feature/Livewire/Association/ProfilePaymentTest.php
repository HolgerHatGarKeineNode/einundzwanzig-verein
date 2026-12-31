<?php

use App\Enums\AssociationStatus;
use App\Models\EinundzwanzigPleb;
use App\Models\PaymentEvent;
use App\Support\NostrAuth;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

function fakeBtcPayStatus(string $status): void
{
    config()->set('services.btc_pay.base_url', 'https://btcpay.test');

    /*
     * `amount` and `currency` are what BTCPay really answers with, and since
     * P5 they are also what decides whether a settlement may be booked at all
     * — an invoice whose amount cannot be read is refused rather than trusted.
     * Leaving them out would have made every test here quietly measure the
     * refusal path instead of the case it names.
     */
    Http::fake([
        'btcpay.test/*' => Http::response([
            'id' => 'invoice-under-test',
            'status' => $status,
            'amount' => '21000',
            'currency' => 'SATS',
            'expirationTime' => now()->subMinutes(5)->toIso8601String(),
        ], 200),
    ]);
}

/*
 * A paid fee is final (owner decision of 2026-11-24: "Wenn Webhook meldet, dass
 * bezahlt, dann ist bezahlt! … eine weitere Abfrage auf BTCPay ist nicht mehr
 * notwendig."), so the two cases below no longer reach BTCPay at all: whatever
 * it would answer, the page shows the booking from this database.
 */
it('keeps a paid payment event when btcpay reports the invoice as expired', function () {
    fakeBtcPayStatus('Expired');

    $pleb = EinundzwanzigPleb::factory()->active()->create();

    $paymentEvent = $pleb->paymentEvents()->create([
        'year' => testFeeYear(),
        'amount' => 21000,
        'paid' => true,
        'event_id' => 'event-paid',
        'btc_pay_invoice' => 'invoice-under-test',
    ]);

    NostrAuth::login($pleb->pubkey);

    Livewire::test('association.profile')
        ->assertSet('invoiceStatus', 'Settled')
        ->assertSet('currentYearIsPaid', true)
        ->call('listenForPayment')
        ->assertSet('currentYearIsPaid', true);

    expect(PaymentEvent::query()->whereKey($paymentEvent->id)->exists())->toBeTrue()
        ->and((bool) $paymentEvent->fresh()->paid)->toBeTrue()
        ->and($paymentEvent->fresh()->btc_pay_invoice)->toBe('invoice-under-test');

    Http::assertNothingSent();
});

it('keeps a paid payment event when btcpay reports the invoice as invalid', function () {
    fakeBtcPayStatus('Invalid');

    $pleb = EinundzwanzigPleb::factory()->active()->create();

    $paymentEvent = $pleb->paymentEvents()->create([
        'year' => testFeeYear(),
        'amount' => 21000,
        'paid' => true,
        'event_id' => 'event-paid',
        'btc_pay_invoice' => 'invoice-under-test',
    ]);

    NostrAuth::login($pleb->pubkey);

    Livewire::test('association.profile')
        ->assertSet('invoiceStatus', 'Settled')
        ->call('listenForPayment')
        ->assertSet('currentYearIsPaid', true);

    expect(PaymentEvent::query()->whereKey($paymentEvent->id)->exists())->toBeTrue()
        ->and((bool) $paymentEvent->fresh()->paid)->toBeTrue()
        ->and($paymentEvent->reversals()->count())->toBe(0);

    Http::assertNothingSent();
});

it('still drops an unpaid expired invoice — the counter-check', function () {
    fakeBtcPayStatus('Expired');

    $pleb = EinundzwanzigPleb::factory()->active()->create();

    $paymentEvent = $pleb->paymentEvents()->create([
        'year' => testFeeYear(),
        'amount' => 21000,
        'paid' => false,
        'event_id' => 'event-unpaid',
        'btc_pay_invoice' => 'invoice-under-test',
    ]);

    NostrAuth::login($pleb->pubkey);

    Livewire::test('association.profile')
        ->assertSet('invoiceStatus', 'Expired')
        ->assertSet('invoiceStatusVariant', 'warning');

    expect(PaymentEvent::query()->whereKey($paymentEvent->id)->exists())->toBeFalse()
        ->and($pleb->paymentEvents()->where('year', testFeeYear())->count())->toBe(1)
        ->and($pleb->paymentEvents()->where('year', testFeeYear())->first()->btc_pay_invoice)->toBeNull();
});

it('makes an applicant a passive member once btcpay reports the invoice settled', function () {
    fakeBtcPayStatus('Settled');

    $pleb = EinundzwanzigPleb::factory()->create([
        'association_status' => AssociationStatus::DEFAULT,
        'statutes_accepted_at' => now(),
        'applied_at' => now(),
    ]);

    $paymentEvent = $pleb->paymentEvents()->create([
        'year' => testFeeYear(),
        'amount' => 21000,
        'paid' => false,
        'event_id' => 'event-settling',
        'btc_pay_invoice' => 'invoice-under-test',
    ]);

    NostrAuth::login($pleb->pubkey);

    Livewire::test('association.profile')->assertSet('currentYearIsPaid', true);

    expect((bool) $paymentEvent->fresh()->paid)->toBeTrue()
        ->and($pleb->fresh()->association_status)->toBe(AssociationStatus::PASSIVE)
        ->and($pleb->membershipGrants()->first()->payment_event_id)->toBe($paymentEvent->id);
});

it('takes the displayed fee from the config, not from the environment name', function () {
    config()->set('einundzwanzig.config.membership_fee', 4242);

    $pleb = EinundzwanzigPleb::factory()->active()->create();

    NostrAuth::login($pleb->pubkey);

    Livewire::test('association.profile')->assertSet('amountToPay', 4242);

    expect((int) $pleb->paymentEvents()->where('year', testFeeYear())->first()->amount)->toBe(4242);
});

it('links the renewal reminder to the open 2027 fee until it is paid', function () {
    $this->travelTo('2027-01-01 00:00:00 Europe/Berlin');
    $pleb = EinundzwanzigPleb::factory()->active()->withPaidYear(2026)->create();
    NostrAuth::login($pleb->pubkey);

    $this->get(route('association.profile'))
        ->assertOk()
        ->assertSee('31. März 2027')
        ->assertSee(route('association.profile').'#membership-fee')
        ->assertDontSee('Du wirst nach Zahlung des Vereinsbeitrages zum Mitglied');

    $fee = $pleb->paymentEvents()->where('year', 2027)->sole();
    expect($fee->paid)->toBeFalsy();

    $fee->update(['paid' => true]);

    $this->get(route('association.profile'))
        ->assertOk()
        ->assertDontSee('Beitrag jetzt bezahlen')
        ->assertSee('Aktuelles Jahr bezahlt');
});

it('switches an open profile to the new fee and bills the server-side year', function () {
    $this->travelTo('2026-12-31T23:59:55+01:00');
    $pleb = EinundzwanzigPleb::factory()->active()->withPaidYear(2026)->create();
    NostrAuth::login($pleb->pubkey);
    $profile = Livewire::test('association.profile')->assertSee('Aktuelles Jahr bezahlt');

    $this->travelTo('2027-01-01T00:00:05+01:00');
    $profile->dispatch('membership-benefits-changed')
        ->assertSee('Mitgliedsbeitrag 2027')
        ->assertDontSee('Aktuelles Jahr bezahlt')
        ->assertDontSee('Zahlung bestätigt')
        ->assertSee('Sats bezahlen');

    config()->set('services.btc_pay.base_url', 'https://btcpay.test');
    Http::fake([
        'btcpay.test/api/v1/stores/*/invoices' => Http::response([
            'id' => 'renewal-2027',
            'checkoutLink' => 'https://btcpay.test/i/renewal-2027',
        ]),
    ]);
    $profile->call('pay', '2026:'.$pleb->pubkey)->assertRedirect('https://btcpay.test/i/renewal-2027');

    Http::assertSent(fn ($request) => $request['metadata']['orderId'] === '2027:'.$pleb->pubkey
        && $request['metadata']['posData']['year'] === 2027);
});

it('does not open a second checkout after the fee was paid elsewhere', function () {
    $this->travelTo('2027-01-01T00:00:05+01:00');
    $member = EinundzwanzigPleb::factory()->active()->withPaidYear(2026)->create();
    NostrAuth::login($member->pubkey);
    $profile = Livewire::test('association.profile')->assertSee('Sats bezahlen');
    $member->paymentEvents()->where('year', 2027)->sole()->update(['paid' => true]);

    $profile->call('pay')->assertNoRedirect()->assertDispatched('membership-paid')
        ->assertSee('Aktuelles Jahr bezahlt')->assertDontSee('Noch keine Rechnung gestartet');

    Http::assertNothingSent();
});
