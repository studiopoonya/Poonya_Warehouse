<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\DamageReportResource;
use App\Http\Resources\VenueResource;
use App\Models\DamageReport;
use App\Models\Item;
use App\Models\Venue;
use App\Services\DamageService;
use App\Services\EventService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Barang rusak. Owner & staff boleh melapor; staff hanya melihat laporannya sendiri.
 * Ubah status & batalkan laporan khusus owner.
 */
class DamageController extends Controller
{
    /** GET /api/damages?status=open|done|all|<status>&venue_id=&item_id=&search= */
    public function index(Request $request)
    {
        $user = $request->user();
        $status = $request->input('status', 'open');

        $reports = DamageReport::with(['item.category', 'venue', 'event', 'reporter', 'resolver'])
            ->when(! $user->isOwner(), fn ($q) => $q->where('reported_by', $user->id))
            ->when($status === 'open', fn ($q) => $q->open())
            ->when($status === 'done', fn ($q) => $q->whereNotIn('status', DamageReport::OPEN))
            ->when(array_key_exists($status, DamageReport::STATUSES), fn ($q) => $q->where('status', $status))
            ->when($request->integer('venue_id'), fn ($q, $id) => $q->where('venue_id', $id))
            ->when($request->integer('item_id'), fn ($q, $id) => $q->where('item_id', $id))
            ->when(trim((string) $request->input('search')), fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('code', 'like', "%{$s}%")
                ->orWhere('description', 'like', "%{$s}%")
                ->orWhereHas('item', fn ($i) => $i->where('name', 'like', "%{$s}%"))))
            ->latest()->orderByDesc('id')
            ->limit(min(500, $request->integer('limit', 300)))
            ->get();

        return DamageReportResource::collection($reports)->additional([
            'summary' => $user->isOwner() ? $this->summary() : null,
        ]);
    }

    /** GET /api/damages/options — venue & barang yang bisa dilaporkan rusak (beserta stok per venue) */
    public function options()
    {
        $inUse = [];
        $venues = Venue::orderBy('sort_order')->orderBy('id')->get();
        foreach ($venues as $v) {
            $inUse[$v->id] = EventService::equipmentInUse($v->id);
        }

        $items = Item::with(['category', 'stocks' => fn ($q) => $q->where('quantity', '>', 0)])
            ->where('is_active', true)
            ->whereHas('stocks', fn ($q) => $q->where('quantity', '>', 0))
            ->orderBy('name')
            ->get()
            ->map(fn (Item $it) => [
                'id' => $it->id,
                'name' => $it->name,
                'unit' => $it->unit,
                'kind' => $it->kind,
                'category' => $it->category?->name,
                // yang ada di tempat (peralatan yang sedang dibawa ke event tidak dihitung)
                'stocks' => $it->stocks->map(fn ($s) => [
                    'venue_id' => $s->venue_id,
                    'quantity' => $s->quantity,
                    'available' => max(0, $s->quantity - ($it->isEquipment() ? ($inUse[$s->venue_id][$it->id] ?? 0) : 0)),
                ])->values(),
            ]);

        return [
            'venues' => $venues->map(fn ($v) => VenueResource::brief($v))->values(),
            'items' => $items,
            'sources' => collect(DamageReport::SOURCES)->except('event'),
        ];
    }

    /** POST /api/damages { item_id, venue_id, quantity, source, description } */
    public function store(Request $request, DamageService $damage)
    {
        $data = $request->validate([
            'item_id' => ['required', Rule::exists('items', 'id')->where('is_active', true)],
            'venue_id' => ['required', 'exists:venues,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'source' => ['nullable', Rule::in(array_keys(DamageReport::SOURCES)), Rule::notIn(['event'])],
            'description' => ['nullable', 'string', 'max:500'],
        ], [
            'item_id.required' => 'Pilih barang yang rusak.',
            'item_id.exists' => 'Barang tidak ditemukan.',
            'venue_id.required' => 'Pilih lokasi barangnya.',
            'quantity.min' => 'Jumlah minimal 1.',
            'source.not_in' => 'Kerusakan saat event dilaporkan lewat laporan pulang event.',
        ]);

        $report = $damage->report(
            $request->user(),
            Item::findOrFail($data['item_id']),
            Venue::findOrFail($data['venue_id']),
            (int) $data['quantity'],
            $data['source'] ?? 'harian',
            $data['description'] ?? null,
        );

        return (new DamageReportResource($report->load(['item.category', 'venue', 'event', 'reporter', 'resolver'])))
            ->response()->setStatusCode(201);
    }

    /** PUT /api/damages/{damage} { status: servis|diperbaiki|diganti|dibuang, quantity?, note? } — owner */
    public function update(Request $request, DamageReport $damage, DamageService $service)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([DamageReport::SERVIS, DamageReport::DIPERBAIKI, DamageReport::DIGANTI, DamageReport::DIBUANG])],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['status.in' => 'Status tidak valid.']);

        $report = $service->update($damage, $request->user(), $data['status'], $data['quantity'] ?? null, $data['note'] ?? null);

        return new DamageReportResource($report->load(['item.category', 'venue', 'event', 'reporter', 'resolver']));
    }

    /** DELETE /api/damages/{damage} — owner, laporan salah input (stok dikembalikan) */
    public function destroy(DamageReport $damage, DamageService $service)
    {
        $service->cancel($damage);

        return response()->noContent();
    }

    /** Ringkasan untuk owner: yang masih rusak, bulan ini, barang paling sering rusak (90 hari) */
    private function summary(): array
    {
        $open = DamageReport::open()->selectRaw('status, COUNT(*) as reports, SUM(quantity) as units')->groupBy('status')->get()->keyBy('status');
        $monthStart = now()->startOfMonth();

        $month = DamageReport::where('created_at', '>=', $monthStart)->sum('quantity');
        $resolved = DamageReport::where('resolved_at', '>=', $monthStart)
            ->selectRaw('status, SUM(quantity) as units')->groupBy('status')->pluck('units', 'status');

        $top = DamageReport::query()
            ->join('items', 'items.id', '=', 'damage_reports.item_id')
            ->where('damage_reports.created_at', '>=', now()->subDays(90))
            ->selectRaw('items.id, items.name, items.unit, SUM(damage_reports.quantity) as units, COUNT(*) as reports')
            ->groupBy('items.id', 'items.name', 'items.unit')
            ->orderByDesc('units')->limit(5)->get()
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'unit' => $r->unit, 'units' => (int) $r->units, 'reports' => (int) $r->reports]);

        $byVenue = DamageReport::open()->selectRaw('venue_id, SUM(quantity) as units')->groupBy('venue_id')->pluck('units', 'venue_id')
            ->map(fn ($u) => (int) $u);

        // nilai barang yang sedang rusak (harga katalog x jumlah)
        $value = (int) DB::table('damage_reports')->join('items', 'items.id', '=', 'damage_reports.item_id')
            ->whereIn('damage_reports.status', DamageReport::OPEN)
            ->sum(DB::raw('damage_reports.quantity * COALESCE(items.price, 0)'));

        return [
            'open' => [
                'reports' => (int) $open->sum('reports'),
                'units' => (int) $open->sum('units'),
                'rusak' => (int) ($open[DamageReport::RUSAK]->units ?? 0),
                'servis' => (int) ($open[DamageReport::SERVIS]->units ?? 0),
                'value' => $value,
            ],
            'month' => [
                'reported' => (int) $month,
                'diperbaiki' => (int) ($resolved[DamageReport::DIPERBAIKI] ?? 0),
                'diganti' => (int) ($resolved[DamageReport::DIGANTI] ?? 0),
                'dibuang' => (int) ($resolved[DamageReport::DIBUANG] ?? 0),
            ],
            'top_items' => $top,
            'by_venue' => $byVenue,
        ];
    }
}
