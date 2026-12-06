<?php

namespace Modules\Crm\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Crm\Models\Client;
use Modules\Identity\Http\Resources\UserResource;

/** @mixin Client */
class ClientResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference(),
            'name' => $this->name,
            'is_vic' => $this->is_vic,
            'contact_name' => $this->contact_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'owner' => new UserResource($this->whenLoaded('owner')),
            'lead_id' => $this->lead_id,
            'trade_licence_no' => $this->trade_licence_no,
            'trade_licence_expires_on' => $this->trade_licence_expires_on?->toDateString(),
            'passport_expires_on' => $this->passport_expires_on?->toDateString(),
            'emirates_id_expires_on' => $this->emirates_id_expires_on?->toDateString(),
            'next_expiry' => $this->nextExpiry(),
            'services' => $this->services ?? [],
            'engagement_started_on' => $this->engagement_started_on?->toDateString(),
            'access_method' => $this->access_method,
            'risk_tier' => $this->risk_tier,
            'client_group' => $this->client_group,
            'notes' => $this->notes,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
