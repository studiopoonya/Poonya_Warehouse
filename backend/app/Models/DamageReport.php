<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DamageReport extends Model
{
    public const RUSAK = 'rusak';

    public const SERVIS = 'servis';

    public const DIPERBAIKI = 'diperbaiki';

    public const DIGANTI = 'diganti';

    public const DIBUANG = 'dibuang';

    public const STATUSES = [
        self::RUSAK => 'Rusak',
        self::SERVIS => 'Diservis',
        self::DIPERBAIKI => 'Diperbaiki',
        self::DIGANTI => 'Diganti baru',
        self::DIBUANG => 'Dibuang',
    ];

    /** Masih belum beres (barangnya belum bisa dipakai) */
    public const OPEN = [self::RUSAK, self::SERVIS];

    /** Status akhir yang mengembalikan barang ke stok (diperbaiki / unit pengganti masuk) */
    public const RESTOCK = [self::DIPERBAIKI, self::DIGANTI];

    public const SOURCES = [
        'harian' => 'Pemakaian harian',
        'event' => 'Event',
        'opname' => 'Ketahuan saat opname',
        'lainnya' => 'Lainnya',
    ];

    protected $fillable = [
        'code', 'item_id', 'venue_id', 'quantity', 'status', 'source', 'event_id', 'description',
        'reported_by', 'resolved_by', 'status_at', 'resolved_at', 'resolution_note',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'status_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    /** Unit yang sedang rusak / diservis: [venue_id][item_id] => jumlah (dihitung sekali per request) */
    public static function openUnits(): array
    {
        return once(function () {
            $map = [];
            foreach (self::open()->selectRaw('venue_id, item_id, SUM(quantity) as units')->groupBy('venue_id', 'item_id')->get() as $r) {
                $map[$r->venue_id][$r->item_id] = (int) $r->units;
            }

            return $map;
        });
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereIn('status', self::OPEN);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
