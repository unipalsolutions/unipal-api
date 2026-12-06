<?php

namespace Modules\Crm\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Crm\Models\Lead;
use Modules\Identity\Http\Resources\UserResource;

/** @mixin Lead */
class LeadResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference(),
            'stage' => $this->stage->value,
            'legacy_ref' => $this->legacy_ref,
            'source' => $this->source->value,
            'source_detail' => $this->source_detail,
            'owner' => new UserResource($this->whenLoaded('owner')),
            'organization_name' => $this->organization_name,
            'is_vic' => $this->is_vic,
            'contact_name' => $this->contact_name,
            'preferred_language' => $this->preferred_language,
            'email' => $this->email,
            'phone' => $this->phone,
            'phone_alt' => $this->phone_alt,
            'industry' => $this->industry,
            'services' => $this->services ?? [],
            'client_type' => $this->client_type,
            'client_group' => $this->client_group,
            'referral_partner' => $this->referral_partner,
            'meetings_count' => $this->meetings_count,
            'minutes_published' => $this->minutes_published,
            'meeting_held_on' => $this->meeting_held_on?->toDateString(),
            'proposal_sent_on' => $this->proposal_sent_on?->toDateString(),
            'proposal_value' => $this->proposal_value,
            'probability' => $this->probability,
            'weighted_value' => $this->weightedValue(),
            'currency' => 'AED',
            'expected_close_on' => $this->expected_close_on?->toDateString(),
            'last_contact_at' => $this->last_contact_at?->toIso8601String(),
            'days_since_last_contact' => $this->daysSinceLastContact(),
            'next_action' => $this->next_action,
            'next_follow_up_on' => $this->next_follow_up_on?->toDateString(),
            'lost_reason' => $this->lost_reason?->value,
            'message' => $this->message,
            'notes' => $this->notes,
            'stage_changed_at' => $this->stage_changed_at->toIso8601String(),
            'days_in_stage' => (int) $this->stage_changed_at->diffInDays(now()),
            'won_at' => $this->won_at?->toIso8601String(),
            'data_quality' => $this->dataQuality(),
            'ageing_status' => $this->ageingStatus(),
            'client_id' => $this->whenLoaded('client', fn () => $this->client?->id),
            'created_at' => $this->created_at->toIso8601String(),
            'activities' => LeadActivityResource::collection($this->whenLoaded('activities')),
        ];
    }
}
