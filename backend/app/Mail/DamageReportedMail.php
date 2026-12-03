<?php

namespace App\Mail;

use App\Models\DamageReport;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Ke owner: ada laporan barang rusak baru */
class DamageReportedMail extends Mailable
{
    public function __construct(public DamageReport $report) {}

    public function envelope(): Envelope
    {
        $r = $this->report;

        return new Envelope(subject: "[Poonya Warehouse] Barang rusak: {$r->item->name} ({$r->quantity} {$r->item->unit}) di {$r->venue->name}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.damage-reported', with: [
            'r' => $this->report,
            'source' => DamageReport::SOURCES[$this->report->source] ?? $this->report->source,
            'url' => rtrim(config('app.frontend_url'), '/').'/damages',
        ]);
    }
}
