<?php

namespace Tests\Feature\Rates;

use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Identity\Enums\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Room;
use App\Modules\Inventory\Models\RoomType;
use App\Modules\Property\Models\Property;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\Models\RatePrice;
use App\Modules\Rates\Models\RateRestriction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Property\Concerns\CreatesPropertyUsers;
use Tests\TestCase;

/**
 * Rates grid (spec §8.2): daily overrides (RTE-02), restrictions (RTE-03), copy forward,
 * optimistic locking with If-Match (spec §8.1) and the rate audit (RTE-09).
 */
class RateGridTest extends TestCase
{
    use CreatesPropertyUsers, RefreshDatabase;

    private Property $hotel;

    private User $manager;

    private RoomType $standard;

    private RoomType $deluxe;

    private RatePlan $bar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrganization();
        // 2026-12-04 is a Friday.
        $this->hotel = $this->property(['currency' => 'NGN', 'business_date' => '2026-12-01']);
        $this->manager = $this->staff($this->hotel, Role::RevenueManager);
        $this->standard = RoomType::factory()->for($this->hotel)->create(['code' => 'STD', 'name' => 'Standard', 'sort_order' => 1]);
        $this->deluxe = RoomType::factory()->for($this->hotel)->create(['code' => 'DLX', 'name' => 'Deluxe', 'sort_order' => 2]);
        Room::factory()->count(3)->for($this->standard)->create();

        $this->bar = RatePlan::create(['property_id' => $this->hotel->id, 'name' => 'Best Available Rate', 'code' => 'BAR', 'meal_plan' => 'room_only']);
        $this->bar->prices()->create(['room_type_id' => $this->standard->id, 'base_price_minor' => 4500000]);
        $this->bar->prices()->create(['room_type_id' => $this->deluxe->id, 'base_price_minor' => 6500000]);
    }

    public function test_the_grid_shows_base_prices_open_nights_and_units_left(): void
    {
        $response = $this->grid('2026-12-01', '2026-12-07')
            ->assertOk()
            ->assertHeader('ETag')
            ->assertJsonPath('data.rate_plan.code', 'BAR')
            ->assertJsonPath('data.currency', 'NGN')
            ->assertJsonPath('data.first_date', '2026-12-01')
            ->assertJsonCount(7, 'data.dates')
            ->assertJsonPath('data.rows.0.room_type.code', 'STD')
            ->assertJsonPath('data.rows.0.days.0.price_minor', 4500000)
            ->assertJsonPath('data.rows.0.days.0.is_override', false)
            ->assertJsonPath('data.rows.0.days.0.available', 3)
            ->assertJsonPath('data.rows.0.days.0.closed', false)
            ->assertJsonPath('data.rows.1.days.0.available', 0)
            ->assertJsonPath('meta.rate_plans.0.code', 'BAR');

        $this->assertSame('"'.trim((string) $response->headers->get('ETag'), '"').'"', $response->json('data.version'));
    }

    public function test_a_bulk_change_sets_weekend_prices_and_restrictions(): void
    {
        $this->bulk([
            'room_type_ids' => [$this->standard->public_id, $this->deluxe->public_id],
            'from' => '2026-12-01', 'to' => '2026-12-14', 'weekdays' => [5, 6],
            'changes' => ['price_minor' => 5500000, 'min_stay' => 2, 'closed_to_arrival' => true],
            'reason' => 'Weekend demand',
        ])->assertOk()->assertJsonPath('data.cells_changed', 8);

        $grid = $this->grid('2026-12-03', '2026-12-05');
        $grid->assertJsonPath('data.rows.0.days.0.price_minor', 4500000)       // Thursday unchanged
            ->assertJsonPath('data.rows.0.days.1.price_minor', 5500000)       // Friday
            ->assertJsonPath('data.rows.0.days.1.is_override', true)
            ->assertJsonPath('data.rows.0.days.1.min_stay', 2)
            ->assertJsonPath('data.rows.1.days.2.closed_to_arrival', true);   // Deluxe Saturday

        $this->assertSame(4, RatePrice::query()->where('room_type_id', $this->standard->id)->count());
    }

    public function test_absent_keys_are_left_alone_and_null_clears(): void
    {
        $this->bulk(['changes' => ['price_minor' => 5000000, 'min_stay' => 3, 'closed' => true]])->assertOk();
        $this->bulk(['changes' => ['min_stay' => null]])->assertOk();

        $this->grid('2026-12-02', '2026-12-02')
            ->assertJsonPath('data.rows.0.days.0.price_minor', 5000000)
            ->assertJsonPath('data.rows.0.days.0.closed', true)
            ->assertJsonPath('data.rows.0.days.0.min_stay', null);

        // Clearing the override and opening the night leaves nothing stored.
        $this->bulk(['changes' => ['price_minor' => null, 'closed' => false]])->assertOk();
        $this->assertSame(0, RatePrice::query()->count());
        $this->assertSame(0, RateRestriction::query()->count());
    }

    public function test_changes_need_the_current_version(): void
    {
        $payload = $this->payload(['changes' => ['price_minor' => 5000000]]);

        $this->api()->putJson('/bff/rates/grid', $payload)
            ->assertStatus(428)->assertJsonPath('code', 'precondition_required');

        $stale = $this->version();
        $this->bulk(['changes' => ['min_stay' => 2]])->assertOk();

        $this->api()->withHeader('If-Match', $stale)->putJson('/bff/rates/grid', $payload)
            ->assertStatus(412)->assertJsonPath('code', 'rates_changed');

        $this->assertSame(0, RatePrice::query()->count());
    }

    public function test_the_response_carries_the_next_version(): void
    {
        $first = $this->bulk(['changes' => ['price_minor' => 5000000]])->json('data.version');

        // The returned version is good for the next change without reloading.
        $this->api()->withHeader('If-Match', $first)->putJson('/bff/rates/grid', $this->payload(['changes' => ['price_minor' => 5100000]]))
            ->assertOk()->assertJsonPath('data.cells_changed', 1);
    }

    public function test_versions_never_repeat_even_when_values_return_to_what_they_were(): void
    {
        $versions = [$this->version()];
        foreach ([5000000, null, 5000000] as $price) {
            $versions[] = $this->bulk(['changes' => ['price_minor' => $price]])->assertOk()->json('data.version');
        }

        $this->assertCount(4, array_unique($versions));
    }

    public function test_copy_forward_repeats_a_weekly_pattern(): void
    {
        // Mon 7 Dec to Sun 13 Dec: weekend price on Fri/Sat, closed on Sunday.
        $this->bulk(['from' => '2026-12-07', 'to' => '2026-12-13', 'weekdays' => [5, 6], 'changes' => ['price_minor' => 6000000]])->assertOk();
        $this->bulk(['from' => '2026-12-13', 'to' => '2026-12-13', 'changes' => ['closed' => true]])->assertOk();

        $this->api()->withHeader('If-Match', $this->version())->postJson('/bff/rates/grid/copy', [
            'rate_plan_id' => $this->bar->public_id,
            'room_type_ids' => [$this->standard->public_id],
            'source_from' => '2026-12-07', 'source_to' => '2026-12-13', 'until' => '2026-12-27',
            'reason' => 'December pattern',
        ])->assertOk()->assertJsonPath('data.cells_changed', 6);

        $this->grid('2026-12-17', '2026-12-21')
            ->assertJsonPath('data.rows.0.days.0.price_minor', 4500000)   // Thu 17
            ->assertJsonPath('data.rows.0.days.1.price_minor', 6000000)   // Fri 18
            ->assertJsonPath('data.rows.0.days.2.price_minor', 6000000)   // Sat 19
            ->assertJsonPath('data.rows.0.days.3.closed', true)           // Sun 20
            ->assertJsonPath('data.rows.0.days.4.closed', false);         // Mon 21

        $entry = AuditEntry::query()->where('event', 'rates_copied')->sole();
        $this->assertSame('December pattern', $entry->properties['reason']);
    }

    public function test_copy_forward_also_clears_what_the_pattern_does_not_have(): void
    {
        $this->bulk(['from' => '2026-12-08', 'to' => '2026-12-08', 'changes' => ['price_minor' => 9900000, 'min_stay' => 4]])->assertOk();

        $this->api()->withHeader('If-Match', $this->version())->postJson('/bff/rates/grid/copy', [
            'rate_plan_id' => $this->bar->public_id, 'room_type_ids' => [$this->standard->public_id],
            'source_from' => '2026-12-07', 'source_to' => '2026-12-07', 'until' => '2026-12-09',
        ])->assertOk();

        $this->grid('2026-12-08', '2026-12-08')
            ->assertJsonPath('data.rows.0.days.0.is_override', false)
            ->assertJsonPath('data.rows.0.days.0.min_stay', null);
    }

    public function test_every_change_is_in_the_rate_audit_with_old_and_new_values(): void
    {
        $this->bulk(['from' => '2026-12-02', 'to' => '2026-12-03', 'changes' => ['price_minor' => 5000000], 'reason' => 'Conference'])->assertOk();

        $entry = AuditEntry::query()->where('event', 'rates_changed')->sole();
        $this->assertSame('Rate plan BAR: rates changed on 2 room-type nights (STD)', $entry->description);
        $this->assertSame('Conference', $entry->properties['reason']);
        // assertEquals: MySQL's JSON type does not keep object key order.
        $this->assertEquals(['room_type' => 'STD', 'date' => '2026-12-02', 'field' => 'price_minor', 'old' => null, 'new' => 5000000], $entry->properties['changes'][0]);
        $this->assertSame($this->hotel->id, $entry->property_id);

        // A change that changes nothing is not recorded.
        $this->bulk(['from' => '2026-12-02', 'to' => '2026-12-03', 'changes' => ['price_minor' => 5000000]])->assertJsonPath('data.cells_changed', 0);
        $this->assertSame(1, AuditEntry::query()->where('event', 'rates_changed')->count());
    }

    public function test_validation(): void
    {
        $this->bulk(['changes' => []])->assertUnprocessable()->assertJsonPath('errors.0.message', 'Choose at least one thing to change.');

        $this->bulk(['from' => '2026-11-30'])->assertUnprocessable()
            ->assertJsonPath('errors.0.message', 'Past nights cannot be changed: start on or after the business date.');

        $this->bulk(['changes' => ['min_stay' => 5, 'max_stay' => 3]])->assertUnprocessable()->assertJsonPath('errors.0.field', 'max_stay');

        $this->bulk(['changes' => ['rate' => 5]])->assertUnprocessable()->assertJsonPath('errors.0.field', 'changes');

        $notSold = RoomType::factory()->for($this->hotel)->create();
        $this->bulk(['room_type_ids' => [$notSold->public_id]])->assertUnprocessable()
            ->assertJsonPath('errors.0.message', 'Choose room types that are sold under this rate plan.');
    }

    public function test_permissions_and_tenancy(): void
    {
        $this->actingAs($this->staff($this->hotel, Role::FrontDeskAgent))->withHeader('X-Property-Id', $this->hotel->public_id)
            ->getJson('/bff/rates/grid?from=2026-12-01&to=2026-12-07')->assertForbidden();

        $otherHotel = $this->property();
        $this->actingAs($this->superAdmin())->withHeader('X-Property-Id', $otherHotel->public_id)
            ->getJson("/bff/rates/grid?rate_plan_id={$this->bar->public_id}&from=2026-12-01&to=2026-12-07")
            ->assertUnprocessable()->assertJsonPath('errors.0.field', 'rate_plan_id');
    }

    private function grid(string $from, string $to): TestResponse
    {
        return $this->api()->getJson("/bff/rates/grid?rate_plan_id={$this->bar->public_id}&from={$from}&to={$to}");
    }

    private function version(): string
    {
        return (string) $this->grid('2026-12-01', '2026-12-01')->json('data.version');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'rate_plan_id' => $this->bar->public_id,
            'room_type_ids' => [$this->standard->public_id],
            'from' => '2026-12-02',
            'to' => '2026-12-02',
            'weekdays' => null,
            'changes' => ['price_minor' => 5000000],
            'reason' => null,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function bulk(array $overrides = []): TestResponse
    {
        return $this->api()->withHeader('If-Match', $this->version())->putJson('/bff/rates/grid', $this->payload($overrides));
    }

    private function api(): static
    {
        return $this->actingAs($this->manager)->withHeader('X-Property-Id', $this->hotel->public_id);
    }
}
