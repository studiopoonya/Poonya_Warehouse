<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DamageReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'item' => [
                'id' => $this->item->id,
                'name' => $this->item->name,
                'unit' => $this->item->unit,
                'kind' => $this->item->kind,
                'category' => $this->item->category?->name,
            ],
            'venue' => VenueResource::brief($this->venue),
            'quantity' => $this->quantity,
            'status' => $this->status,
            'open' => $this->isOpen(),
            'source' => $this->source,
            'event' => $this->event ? ['id' => $this->event->id, 'name' => $this->event->name, 'code' => $this->event->code] : null,
            'description' => $this->description,
            'reporter' => $this->reporter?->name,
            'resolver' => $this->resolver?->name,
            'resolution_note' => $this->resolution_note,
            'status_at' => $this->status_at,
            'resolved_at' => $this->resolved_at,
            'created_at' => $this->created_at,
            // laporan dari event dikoreksi lewat laporan pulang event
            'can_cancel' => $this->isOpen() && ! $this->event_id,
            'days_open' => $this->isOpen() ? (int) $this->created_at->diffInDays(now()) : null,
        ];
    }
}
