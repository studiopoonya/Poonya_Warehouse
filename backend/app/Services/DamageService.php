<?php

namespace App\Services;

use App\Models\DamageReport;
use App\Models\Event;
use App\Models\Item;
use App\Models\Stock;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Alur barang rusak:
 *   report()   owner/staff — lapor rusak: barang keluar dari stok yang bisa dipakai
 *   update()   owner       — rusak -> diservis -> diperbaiki (masuk stok lagi) / diganti baru (unit baru masuk) / dibuang
 *   cancel()   owner       — laporan salah: dihapus, stok dikembalikan
 *   fromEvent()            — dipanggil saat laporan pulang event (peralatan kembali rusak)
 */
class DamageService
{
    public function __construct(private StockService $stock, private MailNotifier $mail) {}

    public function report(User $by, Item $item, Venue $venue, int $qty, string $source, ?string $description): DamageReport
    {
        $report = DB::transaction(function () use ($by, $item, $venue, $qty, $source, $description) {
            // peralatan yang sedang dibawa ke event belum ada di venue, jadi tidak bisa dilaporkan dari sini
            if ($item->isEquipment()) {
                $here = (int) Stock::where('item_id', $item->id)->where('venue_id', $venue->id)->value('quantity');
                $free = $here - (EventService::equipmentInUse($venue->id)[$item->id] ?? 0);
                if ($qty > $free) {
                    throw ValidationException::withMessages(['quantity' => $here > $free
                        ? "{$item->name} di {$venue->name} hanya {$free} yang ada di tempat (sisanya sedang dibawa ke event — laporkan lewat laporan pulang event)."
                        : "Stok {$item->name} di {$venue->name} tidak cukup (tersisa {$here})."]);
                }
            }

            return $this->create($by, $item, $venue, $qty, $source, $description);
        });

        $this->mail->damageReported($report);

        return $report;
    }

    /**
     * Peralatan kembali dari event dalam keadaan rusak. Dipanggil di dalam transaksi laporan pulang.
     * Saat koreksi: jumlah rusak bertambah -> laporan baru; berkurang -> laporan yang masih terbuka dikurangi.
     */
    public function syncFromEvent(Event $event, Item $item, Venue $venue, int $previous, int $now, User $by): void
    {
        $diff = $now - $previous;
        if ($diff > 0) {
            $this->create($by, $item, $venue, $diff, 'event', "Kembali rusak dari event {$event->name}", $event->id);

            return;
        }
        if ($diff === 0) {
            return;
        }

        $remove = -$diff;
        // event yang dilaporkan sebelum ada fitur Barang Rusak: alat rusaknya dulu tidak memotong stok,
        // jadi mengurangi jumlah rusaknya juga tidak perlu mengembalikan stok
        if (! DamageReport::where('event_id', $event->id)->where('item_id', $item->id)->exists()) {
            return;
        }
        $open = DamageReport::open()->where('event_id', $event->id)->where('item_id', $item->id)->latest('id')->lockForUpdate()->get();
        if ($open->sum('quantity') < $remove) {
            throw ValidationException::withMessages(['items' => "{$item->name}: laporan rusaknya sudah diproses di menu Barang Rusak, jadi jumlah rusak tidak bisa dikurangi lagi dari sini."]);
        }
        foreach ($open as $r) {
            if ($remove === 0) {
                break;
            }
            $take = min($remove, $r->quantity);
            $this->stock->apply($item, $venue, $take, 'damaged', "Koreksi event {$event->name}: ternyata tidak rusak", eventId: $event->id, damageReportId: $r->id);
            $take === $r->quantity ? $r->delete() : $r->update(['quantity' => $r->quantity - $take]);
            $remove -= $take;
        }
    }

    /**
     * Ubah status. $qty < jumlah laporan = sebagian saja (laporan dipecah,
     * sisanya tetap di status lama). Status akhir tidak bisa diubah lagi.
     */
    public function update(DamageReport $report, User $by, string $status, ?int $qty = null, ?string $note = null): DamageReport
    {
        return DB::transaction(function () use ($report, $by, $status, $qty, $note) {
            $report = DamageReport::whereKey($report->id)->lockForUpdate()->firstOrFail();
            if (! $report->isOpen()) {
                throw ValidationException::withMessages(['status' => 'Laporan ini sudah selesai dan tidak bisa diubah lagi.']);
            }
            if ($status === $report->status) {
                throw ValidationException::withMessages(['status' => 'Statusnya sudah '.DamageReport::STATUSES[$status].'.']);
            }
            if ($status === DamageReport::RUSAK) {
                throw ValidationException::withMessages(['status' => 'Barang yang sedang diservis tidak bisa dikembalikan ke status rusak.']);
            }

            $qty ??= $report->quantity;
            if ($qty < 1 || $qty > $report->quantity) {
                throw ValidationException::withMessages(['quantity' => "Jumlah harus 1 sampai {$report->quantity}."]);
            }

            // sebagian saja -> pecah: laporan lama dikurangi, bagian yang diproses jadi laporan sendiri
            $target = $report;
            if ($qty < $report->quantity) {
                $report->update(['quantity' => $report->quantity - $qty]);
                $target = $report->replicate(['code']);
                $target->quantity = $qty;
                $target->save();
                $this->withCode($target);
            }

            $final = ! in_array($status, DamageReport::OPEN, true);
            $target->update([
                'status' => $status,
                'status_at' => now(),
                'resolved_by' => $by->id,
                'resolved_at' => $final ? now() : null,
                'resolution_note' => $note !== null && $note !== '' ? $note : $target->resolution_note,
            ]);

            if (in_array($status, DamageReport::RESTOCK, true)) {
                $label = $status === DamageReport::DIPERBAIKI ? 'Selesai diperbaiki' : 'Unit pengganti masuk';
                $this->stock->apply($target->item, $target->venue, $qty, $status === DamageReport::DIPERBAIKI ? 'repaired' : 'replaced', "{$label} ({$target->code})", damageReportId: $target->id);
            }

            return $target->fresh();
        });
    }

    /** Laporan salah input: dihapus dan stoknya dikembalikan. Yang dari event dikoreksi lewat laporan pulang event. */
    public function cancel(DamageReport $report): void
    {
        if (! $report->isOpen()) {
            throw ValidationException::withMessages(['report' => 'Laporan yang sudah selesai tidak bisa dibatalkan.']);
        }
        if ($report->event_id) {
            throw ValidationException::withMessages(['report' => 'Laporan dari event dikoreksi lewat halaman event (ubah jumlah rusak di laporan pulang).']);
        }

        DB::transaction(function () use ($report) {
            $this->stock->apply($report->item, $report->venue, $report->quantity, 'damaged', "Laporan rusak {$report->code} dibatalkan", damageReportId: $report->id);
            $report->delete();
        });
    }

    private function create(User $by, Item $item, Venue $venue, int $qty, string $source, ?string $description, ?int $eventId = null): DamageReport
    {
        $report = DamageReport::create([
            'item_id' => $item->id, 'venue_id' => $venue->id, 'quantity' => $qty, 'status' => DamageReport::RUSAK,
            'source' => $source, 'event_id' => $eventId, 'description' => $description,
            'reported_by' => $by->id, 'status_at' => now(),
        ]);
        $this->withCode($report);
        $this->stock->apply($item, $venue, -$qty, 'damaged', "Rusak ({$report->code})".($description ? ": {$description}" : ''), eventId: $eventId, damageReportId: $report->id);

        return $report;
    }

    private function withCode(DamageReport $report): void
    {
        $report->update(['code' => 'DMG-'.now()->format('ymd').'-'.str_pad($report->id, 4, '0', STR_PAD_LEFT)]);
    }
}
