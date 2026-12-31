<?php

use App\Enums\AssociationStatus;
use App\Models\EinundzwanzigPleb;
use App\Models\PaymentEvent;

beforeEach(function () {
    PaymentEvent::query()->delete();
    EinundzwanzigPleb::query()->delete();
});

test('returns paid members for a specific year', function () {
    $member1 = EinundzwanzigPleb::factory()->create([
        'npub' => 'npub1abc',
        'pubkey' => 'pubkey1',
        'nip05_handle' => 'user1@example.com',
        'association_status' => AssociationStatus::ACTIVE,
    ]);

    $member2 = EinundzwanzigPleb::factory()->create([
        'npub' => 'npub2def',
        'pubkey' => 'pubkey2',
        'nip05_handle' => 'user2@example.com',
        'association_status' => AssociationStatus::ACTIVE,
    ]);

    $member3 = EinundzwanzigPleb::factory()->create([
        'npub' => 'npub3ghi',
        'pubkey' => 'pubkey3',
        'association_status' => AssociationStatus::ACTIVE,
    ]);

    $year = 2024;

    PaymentEvent::factory()->create([
        'einundzwanzig_pleb_id' => $member1->id,
        'year' => $year,
        'paid' => true,
    ]);

    PaymentEvent::factory()->create([
        'einundzwanzig_pleb_id' => $member2->id,
        'year' => $year,
        'paid' => true,
    ]);

    PaymentEvent::factory()->create([
        'einundzwanzig_pleb_id' => $member3->id,
        'year' => $year,
        'paid' => false,
    ]);

    PaymentEvent::factory()->create([
        'einundzwanzig_pleb_id' => $member1->id,
        'year' => 2023,
        'paid' => true,
    ]);

    $response = $this->getJson("/api/members/{$year}");

    $response->assertStatus(200);

    $response->assertJsonCount(2);

    $response->assertJsonFragment([
        'npub' => 'npub1abc',
        'pubkey' => 'pubkey1',
        'nip05_handle' => 'user1@example.com',
    ]);

    $response->assertJsonFragment([
        'npub' => 'npub2def',
        'pubkey' => 'pubkey2',
        'nip05_handle' => 'user2@example.com',
    ]);

    $response->assertJsonMissing([
        'npub' => 'npub3ghi',
    ]);
});

test('returns empty array when no members paid for year', function () {
    $year = 2024;

    $response = $this->getJson("/api/members/{$year}");

    $response->assertStatus(200);

    $response->assertJson([]);
});

test('only returns npub, pubkey, and nip05_handle fields', function () {
    $member = EinundzwanzigPleb::factory()->create([
        'npub' => 'npub1abc',
        'pubkey' => 'pubkey1',
        'nip05_handle' => 'user1@example.com',
        'association_status' => AssociationStatus::ACTIVE,
    ]);

    PaymentEvent::factory()->create([
        'einundzwanzig_pleb_id' => $member->id,
        'year' => 2024,
        'paid' => true,
    ]);

    $response = $this->getJson('/api/members/2024');

    $response->assertStatus(200);

    $json = $response->json();
    expect($json[0])->toHaveKeys(['id', 'npub', 'pubkey', 'nip05_handle'])->not->toHaveKeys([
        'email',
        'association_status',
        'no_email',
        'application_for',
    ]);
});

test('includes nip05_handle in response when available', function () {
    $member = EinundzwanzigPleb::factory()->create([
        'npub' => 'npub1abc',
        'pubkey' => 'pubkey1',
        'nip05_handle' => 'verified@example.com',
        'association_status' => AssociationStatus::ACTIVE,
    ]);

    PaymentEvent::factory()->create([
        'einundzwanzig_pleb_id' => $member->id,
        'year' => 2024,
        'paid' => true,
    ]);

    $response = $this->getJson('/api/members/2024');

    $response->assertStatus(200);

    $response->assertJsonFragment([
        'nip05_handle' => 'verified@example.com',
    ]);
});

test('nip05_handle is null in response when not set', function () {
    $member = EinundzwanzigPleb::factory()->create([
        'npub' => 'npub1abc',
        'pubkey' => 'pubkey1',
        'nip05_handle' => null,
        'association_status' => AssociationStatus::ACTIVE,
    ]);

    PaymentEvent::factory()->create([
        'einundzwanzig_pleb_id' => $member->id,
        'year' => 2024,
        'paid' => true,
    ]);

    $response = $this->getJson('/api/members/2024');

    $response->assertStatus(200);

    $json = $response->json();
    expect($json[0]['nip05_handle'])->toBeNull();
});

it('rejects invalid directory years before querying the integer fee year', function (string $year) {
    $this->getJson('/api/members/'.$year)->assertNotFound();
})->with(['unknown', 'current2027', '2027x', '202', '999999999999']);

it('keeps eligible NIP-05 handles in the 2027 directory only during the renewal grace period', function () {
    $this->travelTo('2027-03-31 12:00:00');

    $renewing = EinundzwanzigPleb::factory()->withPaidYear(2026)->create([
        'association_status' => AssociationStatus::PASSIVE,
        'nip05_handle' => 'renewing',
    ]);
    $paid = EinundzwanzigPleb::factory()->active()->withPaidYear(2026)->withPaidYear(2027)->create();
    EinundzwanzigPleb::factory()->active()->withPaidYear(2025)->create();
    EinundzwanzigPleb::factory()->withPaidYear(2026)->create();
    EinundzwanzigPleb::factory()->active()->withPaidYear(2026)->create([
        'pubkey' => EinundzwanzigPleb::TOMBSTONE_PREFIX.fake()->sha1(),
    ]);

    $this->getJson('/api/members/2027')
        ->assertOk()
        ->assertJsonCount(2)
        ->assertJsonFragment(['id' => $renewing->id, 'nip05_handle' => 'renewing'])
        ->assertJsonFragment(['id' => $paid->id]);

    $this->getJson('/api/members/2028')->assertOk()->assertExactJson([]);

    $this->travelTo('2027-04-01 12:00:00');
    $this->getJson('/api/members/2027')
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $paid->id);
});

it('switches the current service directory at Berlin midnight and expires only the grace entries in April', function () {
    $previous = EinundzwanzigPleb::factory()->active()->withPaidYear(2026)->create();
    $renewed = EinundzwanzigPleb::factory()->active()->withPaidYear(2027)->create();

    $this->travelTo('2026-12-31T23:59:59+01:00');
    $this->getJson('/api/members/current')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $previous->id);

    $this->travelTo('2027-01-01T00:00:00+01:00');
    $this->getJson('/api/members/current')->assertOk()->assertJsonCount(2)
        ->assertJsonFragment(['id' => $previous->id])->assertJsonFragment(['id' => $renewed->id]);

    $this->travelTo('2027-04-01T00:00:00+02:00');
    $this->getJson('/api/members/current')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $renewed->id);

    $this->travelTo('2028-01-01T00:00:00+01:00');
    $this->getJson('/api/members/current')->assertOk()->assertExactJson([]);
});
