<?php

namespace Tests\Feature;

use App\Mail\EventCompletedMail;
use App\Models\Item;
use App\Models\Stock;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Langkah "Tell me about the event": cerita staff + masukan equipment saat menyelesaikan event */
class EventStoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_story_and_equipment_feedback_are_saved_shown_and_emailed(): void
    {
        Mail::fake();
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@test.id', 'password' => 'rahasia123', 'role' => User::ROLE_OWNER, 'is_active' => true]);
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@test.id', 'password' => 'rahasia123', 'role' => User::ROLE_STAFF, 'is_active' => true]);
        $gudang = Venue::create(['name' => 'Warehouse', 'slug' => 'warehouse', 'type' => 'warehouse', 'sort_order' => 1]);
        $kamera = Item::create(['sku' => 'KAM', 'name' => 'Kamera', 'unit' => 'unit', 'kind' => Item::EQUIPMENT, 'is_active' => true]);
        Stock::create(['item_id' => $kamera->id, 'venue_id' => $gudang->id, 'quantity' => 2]);

        $event = $this->actingAs($staff)->postJson('/api/events', [
            'name' => 'Wedding B', 'event_date' => now()->toDateString(),
            'items' => [['item_id' => $kamera->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        $this->actingAs($staff)->putJson("/api/events/{$event}/return", [
            'items' => [['item_id' => $kamera->id, 'qty_returned' => 1]],
            'report_note' => "Ramai banget, antre panjang.\nKlien puas.",
            'equipment_feedback' => '  Butuh lighting tambahan, ruangannya gelap  ',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.report_note', "Ramai banget, antre panjang.\nKlien puas.")
            ->assertJsonPath('data.equipment_feedback', 'Butuh lighting tambahan, ruangannya gelap');

        Mail::assertSent(EventCompletedMail::class, fn ($m) => str_contains($m->render(), 'Butuh lighting tambahan') && str_contains($m->render(), 'Klien puas'));

        // koreksi owner tanpa mengirim cerita/masukan: isinya tetap
        $this->actingAs($owner)->putJson("/api/events/{$event}/return", ['items' => [['item_id' => $kamera->id, 'qty_returned' => 1]]])
            ->assertOk()->assertJsonPath('data.equipment_feedback', 'Butuh lighting tambahan, ruangannya gelap');

        // dikosongkan (checkbox tidak dicentang) -> hilang
        $this->actingAs($owner)->putJson("/api/events/{$event}/return", ['items' => [['item_id' => $kamera->id, 'qty_returned' => 1]], 'equipment_feedback' => ''])
            ->assertOk()->assertJsonPath('data.equipment_feedback', null);
    }
}
