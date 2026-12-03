@extends('mail.layout')
@section('title', 'Barang rusak: '.$r->item->name)

@section('content')
    <div style="display:inline-block;background:#fdecea;color:#c4372b;font-size:12px;font-weight:600;padding:3px 10px;border-radius:99px;">Barang rusak</div>
    <h1 style="font-size:22px;margin:12px 0 6px;letter-spacing:-.02em;">{{ $r->quantity }} {{ $r->item->unit }} {{ $r->item->name }} rusak</h1>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:14px 0;background:#f8f9f6;border:1px solid #e6e8e1;border-radius:12px;">
        <tr><td style="padding:14px 16px;font-size:14px;line-height:1.8;">
            📍 {{ $r->venue->name }}<br>
            🏷️ {{ $source }}@if($r->event) — {{ $r->event->name }}@endif<br>
            👤 Dilaporkan {{ $r->reporter?->name ?? '-' }} · {{ $r->created_at->locale('id')->translatedFormat('d M Y, H:i') }}<br>
            @if($r->description)<span style="color:#7a8076;">“{{ $r->description }}”</span><br>@endif
            <span style="color:#7a8076;font-size:12px;">{{ $r->code }}</span>
        </td></tr>
    </table>

    <p style="font-size:14px;line-height:1.6;margin:0;">
        Barang ini sudah dikeluarkan dari stok yang bisa dipakai. Setelah diservis, diganti, atau dibuang, ubah statusnya di menu <b>Barang Rusak</b>.
    </p>
    <div style="margin-top:20px;">
        <a href="{{ $url }}" style="display:inline-block;background:#121412;color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;padding:11px 18px;border-radius:10px;">Lihat barang rusak →</a>
    </div>
@endsection
