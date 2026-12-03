<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan barang rusak: setiap kasus dicatat dari dilaporkan sampai selesai
 * (diperbaiki / diganti baru / dibuang). Barang rusak dikeluarkan dari stok yang bisa dipakai.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('damage_reports', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->nullable()->unique();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('venue_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->string('status', 20)->default('rusak');   // rusak | servis | diperbaiki | diganti | dibuang
            $table->string('source', 20)->default('harian');  // harian | event | opname | lainnya
            $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
            $table->text('description')->nullable();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('status_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();

            $table->index(['status', 'venue_id']);
            $table->index(['item_id', 'status']);
            $table->index('created_at');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('damage_report_id')->nullable()->after('event_id')->constrained()->nullOnDelete();
        });

        $this->convertOldConditionFlags();
    }

    /**
     * Sebelumnya peralatan hanya diberi tanda "rusak/servis" per venue tanpa jumlah.
     * Tanda lama itu diubah jadi 1 laporan rusak (1 unit dikeluarkan dari stok), supaya tidak hilang.
     */
    private function convertOldConditionFlags(): void
    {
        $now = now();
        $flagged = DB::table('stocks')->whereIn('condition', ['rusak', 'servis'])->where('quantity', '>', 0)->get();

        foreach ($flagged as $s) {
            $id = DB::table('damage_reports')->insertGetId([
                'item_id' => $s->item_id, 'venue_id' => $s->venue_id, 'quantity' => 1,
                'status' => $s->condition, 'source' => 'lainnya',
                'description' => 'Dari tanda kondisi lama (jumlah unit belum diketahui, cek & sesuaikan).',
                'status_at' => $s->condition_at ?? $now, 'created_at' => $s->condition_at ?? $now, 'updated_at' => $now,
            ]);
            DB::table('damage_reports')->where('id', $id)->update(['code' => 'DMG-'.$now->format('ymd').'-'.str_pad($id, 4, '0', STR_PAD_LEFT)]);
            DB::table('stocks')->where('id', $s->id)->update(['quantity' => $s->quantity - 1, 'condition' => 'baik', 'condition_at' => $now]);
            DB::table('stock_movements')->insert([
                'item_id' => $s->item_id, 'venue_id' => $s->venue_id, 'type' => 'damaged', 'change' => -1,
                'balance_after' => $s->quantity - 1, 'damage_report_id' => $id,
                'note' => 'Barang rusak (dari tanda kondisi lama)', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('damage_report_id');
        });
        Schema::dropIfExists('damage_reports');
    }
};
