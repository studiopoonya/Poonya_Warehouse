<?php

namespace Tests\Feature;

use App\Mail\DamageReportedMail;
use App\Models\DamageReport;
use App\Models\EventItem;
use App\Models\Item;
use App\Models\Stock;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DamageReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    private Venue $gudang;

    private Venue $booth;

    private Item $kamera;

    private Item $kertas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::create(['name' => 'Owner', 'email' => 'owner@test.id', 'password' => 'rahasia123', 'role' => User::ROLE_OWNER, 'is_active' => true]);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@test.id', 'password' => 'rahasia123', 'role' => User::ROLE_STAFF, 'is_active' => true]);
        $this->gudang = Venue::create(['name' => 'Warehouse', 'slug' => 'warehouse', 'type' => 'warehouse', 'sort_order' => 1]);
        $this->booth = Venue::create(['name' => 'Box SAT', 'slug' => 'box-sat', 'type' => 'booth', 'sort_order' => 2]);
        $this->kamera = Item::create(['sku' => 'KAM', 'name' => 'Kamera', 'unit' => 'unit', 'kind' => Item::EQUIPMENT, 'price' => 5000000, 'is_active' => true]);
        $this->kertas = Item::create(['sku' => 'KRT', 'name' => 'Kertas', 'unit' => 'lembar', 'kind' => Item::CONSUMABLE, 'price' => 3000, 'is_active' => true]);
        Stock::create(['item_id' => $this->kamera->id, 'venue_id' => $this->gudang->id, 'quantity' => 5]);
        Stock::create(['item_id' => $this->kamera->id, 'venue_id' => $this->booth->id, 'quantity' => 2]);
        Stock::create(['item_id' => $this->kertas->id, 'venue_id' => $this->booth->id, 'quantity' => 100]);
        Mail::fake();
    }

    private function qty(Item $item, Venue $venue): int
    {
        return (int) Stock::where('item_id', $item->id)->where('venue_id', $venue->id)->value('quantity');
    }

    private function report(User $as, array $data)
    {
        return $this->actingAs($as)->postJson('/api/damages', $data + ['source' => 'harian']);
    }

    public function test_staff_reports_damage_and_stock_is_taken_out(): void
    {
        $res = $this->report($this->staff, ['item_id' => $this->kamera->id, 'venue_id' => $this->booth->id, 'quantity' => 1, 'description' => 'Lensa retak'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'rusak')
            ->assertJsonPath('data.reporter', 'Staff');

        $this->assertStringStartsWith('DMG-', $res->json('data.code'));
        $this->assertSame(1, $this->qty($this->kamera, $this->booth));
        $this->assertDatabaseHas('stock_movements', ['type' => 'damaged', 'change' => -1, 'damage_report_id' => $res->json('data.id')]);
        Mail::assertSent(DamageReportedMail::class, fn ($m) => $m->hasTo('owner@test.id'));
    }

    public function test_cannot_report_more_than_in_stock(): void
    {
        $this->report($this->staff, ['item_id' => $this->kamera->id, 'venue_id' => $this->booth->id, 'quantity' => 3])
            ->assertStatus(422);
        $this->report($this->staff, ['item_id' => $this->kertas->id, 'venue_id' => $this->booth->id, 'quantity' => 101])
            ->assertStatus(422);
        $this->assertSame(0, DamageReport::count());
    }

    public function test_staff_only_sees_own_reports_and_cannot_change_status(): void
    {
        $mine = $this->report($this->staff, ['item_id' => $this->kertas->id, 'venue_id' => $this->booth->id, 'quantity' => 5])->json('data.id');
        $this->report($this->owner, ['item_id' => $this->kertas->id, 'venue_id' => $this->booth->id, 'quantity' => 2]);

        $this->actingAs($this->staff)->getJson('/api/damages')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('summary', null);
        $this->actingAs($this->staff)->putJson("/api/damages/{$mine}", ['status' => 'dibuang'])->assertForbidden();
        $this->actingAs($this->staff)->deleteJson("/api/damages/{$mine}")->assertForbidden();
        $this->actingAs($this->owner)->getJson('/api/damages')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('summary.open.units', 7);
    }

    public function test_full_flow_service_then_repaired_returns_stock(): void
    {
        $id = $this->report($this->owner, ['item_id' => $this->kamera->id, 'venue_id' => $this->gudang->id, 'quantity' => 2])->json('data.id');
        $this->assertSame(3, $this->qty($this->kamera, $this->gudang));

        $this->actingAs($this->owner)->putJson("/api/damages/{$id}", ['status' => 'servis', 'note' => 'Dibawa ke toko servis'])
            ->assertOk()->assertJsonPath('data.status', 'servis')->assertJsonPath('data.open', true);
        $this->assertSame(3, $this->qty($this->kamera, $this->gudang));

        $this->actingAs($this->owner)->putJson("/api/damages/{$id}", ['status' => 'diperbaiki'])
            ->assertOk()->assertJsonPath('data.open', false)->assertJsonPath('data.resolver', 'Owner');
        $this->assertSame(5, $this->qty($this->kamera, $this->gudang));

        // status akhir terkunci
        $this->actingAs($this->owner)->putJson("/api/damages/{$id}", ['status' => 'dibuang'])->assertStatus(422);
    }

    public function test_partial_resolution_splits_the_report(): void
    {
        $id = $this->report($this->owner, ['item_id' => $this->kertas->id, 'venue_id' => $this->booth->id, 'quantity' => 10])->json('data.id');
        $this->assertSame(90, $this->qty($this->kertas, $this->booth));

        $this->actingAs($this->owner)->putJson("/api/damages/{$id}", ['status' => 'diganti', 'quantity' => 4])
            ->assertOk()->assertJsonPath('data.quantity', 4)->assertJsonPath('data.status', 'diganti');

        $this->assertSame(94, $this->qty($this->kertas, $this->booth));
        $this->assertSame(6, DamageReport::find($id)->quantity);
        $this->assertSame('rusak', DamageReport::find($id)->status);
        $this->assertSame(2, DamageReport::count());

        $this->actingAs($this->owner)->putJson("/api/damages/{$id}", ['status' => 'dibuang', 'quantity' => 7])->assertStatus(422);
        $this->actingAs($this->owner)->putJson("/api/damages/{$id}", ['status' => 'dibuang'])->assertOk();
        $this->assertSame(94, $this->qty($this->kertas, $this->booth)); // dibuang: stok tidak kembali
    }

    public function test_owner_cancels_wrong_report_and_stock_is_restored(): void
    {
        $id = $this->report($this->staff, ['item_id' => $this->kertas->id, 'venue_id' => $this->booth->id, 'quantity' => 3])->json('data.id');
        $this->actingAs($this->owner)->deleteJson("/api/damages/{$id}")->assertNoContent();
        $this->assertSame(100, $this->qty($this->kertas, $this->booth));
        $this->assertSame(0, DamageReport::count());
    }

    public function test_equipment_broken_at_event_creates_report_and_correction_adjusts_it(): void
    {
        $event = $this->actingAs($this->staff)->postJson('/api/events', [
            'name' => 'Wedding A', 'event_date' => now()->toDateString(), 'source_venue_id' => $this->gudang->id,
            'items' => [['item_id' => $this->kamera->id, 'quantity' => 3, 'checked' => true]],
        ])->assertCreated()->json('data.id');

        // sedang dibawa: hanya 2 kamera yang ada di gudang, tidak bisa lapor rusak 3 dari gudang
        $this->report($this->owner, ['item_id' => $this->kamera->id, 'venue_id' => $this->gudang->id, 'quantity' => 3])->assertStatus(422);

        // pulang: 1 baik, 2 rusak
        $this->actingAs($this->staff)->putJson("/api/events/{$event}/return", ['items' => [
            ['item_id' => $this->kamera->id, 'qty_returned' => 1, 'qty_damaged' => 2],
        ]])->assertOk();

        $this->assertSame(3, $this->qty($this->kamera, $this->gudang));
        $r = DamageReport::where('event_id', $event)->sole();
        $this->assertSame(2, $r->quantity);
        $this->assertSame('event', $r->source);
        // laporan dari event tidak bisa dibatalkan dari menu barang rusak
        $this->actingAs($this->owner)->deleteJson("/api/damages/{$r->id}")->assertStatus(422);

        // koreksi owner: ternyata cuma 1 rusak, 2 kembali baik
        $this->actingAs($this->owner)->putJson("/api/events/{$event}/return", ['items' => [
            ['item_id' => $this->kamera->id, 'qty_returned' => 2, 'qty_damaged' => 1],
        ]])->assertOk();
        $this->assertSame(4, $this->qty($this->kamera, $this->gudang));
        $this->assertSame(1, DamageReport::where('event_id', $event)->sum('quantity'));

        // koreksi: 0 baik, 1 rusak, 2 hilang (stok berkurang lagi 2, rusak tetap 1)
        $this->actingAs($this->owner)->putJson("/api/events/{$event}/return", ['items' => [
            ['item_id' => $this->kamera->id, 'qty_returned' => 0, 'qty_damaged' => 1],
        ]])->assertOk();
        $this->assertSame(2, $this->qty($this->kamera, $this->gudang));

        // setelah diproses (dibuang), jumlah rusak tidak bisa dikurangi dari event lagi
        $this->actingAs($this->owner)->putJson('/api/damages/'.DamageReport::where('event_id', $event)->value('id'), ['status' => 'dibuang'])->assertOk();
        $this->actingAs($this->owner)->putJson("/api/events/{$event}/return", ['items' => [
            ['item_id' => $this->kamera->id, 'qty_returned' => 1, 'qty_damaged' => 0],
        ]])->assertStatus(422);
    }

    public function test_correcting_old_event_without_damage_reports_does_not_fail(): void
    {
        $event = $this->actingAs($this->staff)->postJson('/api/events', [
            'name' => 'Event lama', 'event_date' => now()->toDateString(), 'source_venue_id' => $this->gudang->id,
            'items' => [['item_id' => $this->kamera->id, 'quantity' => 2]],
        ])->json('data.id');
        $this->actingAs($this->staff)->putJson("/api/events/{$event}/return", ['items' => [['item_id' => $this->kamera->id, 'qty_returned' => 2]]])->assertOk();
        // simulasi data lama: 1 rusak tercatat tanpa laporan Barang Rusak (stok tidak dipotong)
        EventItem::where('event_id', $event)->update(['qty_returned' => 1, 'qty_damaged' => 1]);

        $this->actingAs($this->owner)->putJson("/api/events/{$event}/return", ['items' => [['item_id' => $this->kamera->id, 'qty_returned' => 2, 'qty_damaged' => 0]]])
            ->assertOk();
        $this->assertSame(5, $this->qty($this->kamera, $this->gudang));
        $this->assertSame(0, DamageReport::count());
    }

    public function test_damaged_units_show_in_stock_views_and_notifications(): void
    {
        $this->report($this->staff, ['item_id' => $this->kamera->id, 'venue_id' => $this->booth->id, 'quantity' => 2]);

        // semua unit rusak: barang tetap muncul di halaman venue dengan jumlah rusaknya
        $this->actingAs($this->owner)->getJson("/api/venues/{$this->booth->id}")->assertOk()
            ->assertJsonFragment(['quantity' => 0, 'damaged' => 2]);
        $item = collect($this->actingAs($this->owner)->getJson('/api/items')->json('data'))->firstWhere('id', $this->kamera->id);
        $this->assertSame(2, collect($item['stocks'])->firstWhere('venue_id', $this->booth->id)['damaged']);

        $types = collect($this->actingAs($this->owner)->getJson('/api/notifications')->json('data'))->pluck('type');
        $this->assertContains('damage', $types);

        $this->actingAs($this->owner)->get('/api/reports/damages')->assertOk()
            ->assertHeader('content-disposition');
    }

    public function test_options_list_items_with_available_stock(): void
    {
        $res = $this->actingAs($this->staff)->getJson('/api/damages/options')->assertOk();
        $this->assertCount(2, $res->json('venues'));
        $kam = collect($res->json('items'))->firstWhere('id', $this->kamera->id);
        $this->assertSame(5, collect($kam['stocks'])->firstWhere('venue_id', $this->gudang->id)['available']);
        $this->assertArrayNotHasKey('event', $res->json('sources'));
    }

    public function test_event_source_cannot_be_chosen_manually_and_email_can_be_disabled(): void
    {
        $this->report($this->staff, ['item_id' => $this->kertas->id, 'venue_id' => $this->booth->id, 'quantity' => 1, 'source' => 'event'])
            ->assertStatus(422);

        $this->actingAs($this->owner)->putJson('/api/settings/notifications', ['emails' => ['owner@test.id'], 'damage' => false])->assertOk()
            ->assertJsonPath('data.damage', false);
        $this->report($this->staff, ['item_id' => $this->kertas->id, 'venue_id' => $this->booth->id, 'quantity' => 1])->assertCreated();
        Mail::assertNothingSent();
    }
}
