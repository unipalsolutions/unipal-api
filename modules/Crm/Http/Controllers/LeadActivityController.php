<?php

namespace Modules\Crm\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Crm\Enums\ActivityOutcome;
use Modules\Crm\Enums\ActivityType;
use Modules\Crm\Http\Resources\LeadActivityResource;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\LeadActivity;
use Modules\Identity\Enums\Ability;
use Modules\Identity\Models\Company;

class LeadActivityController
{
    /** The company's activity log (the sheet's Activity Log tab), newest first. */
    public function index(Request $request, Company $company): AnonymousResourceCollection
    {
        $request->user()->authorizeIn($company, Ability::CrmView);
        $filters = $request->validate([
            'user_id' => ['nullable', 'string'],
            'type' => ['nullable', Rule::enum(ActivityType::class)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $activities = LeadActivity::query()
            ->whereHas('lead', fn ($q) => $q->where('company_id', $company->id))
            ->with(['user', 'lead.company'])
            ->when($filters['user_id'] ?? null, fn ($q, $user) => $q->where('user_id', $user))
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->whereDate('occurred_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->whereDate('occurred_at', '<=', $to))
            ->latest('occurred_at')
            ->paginate(50);

        return LeadActivityResource::collection($activities);
    }

    /**
     * Logs a call, WhatsApp message, meeting, email or note, and moves the lead with it: last contact,
     * next follow-up and next action, the meeting count and dates, as the BDs did by hand in the sheet.
     */
    public function store(Request $request, Company $company, Lead $lead): LeadActivityResource
    {
        $request->user()->authorizeIn($company, Ability::CrmManage);
        $data = $request->validate([
            'type' => ['required', Rule::enum(ActivityType::class)],
            'outcome' => ['nullable', Rule::enum(ActivityOutcome::class)],
            'notes' => ['nullable', 'string', 'max:5000'],
            'next_step' => ['nullable', 'string', 'max:255'],
            'duration_minutes' => ['nullable', 'integer', 'between:0,1440'],
            'next_follow_up_on' => ['nullable', 'date'],
            'occurred_at' => ['nullable', 'date'],
        ]);
        $data['occurred_at'] ??= now();

        $activity = DB::transaction(function () use ($request, $lead, $data) {
            $activity = $lead->activities()->make($data);
            $activity->user()->associate($request->user());
            $activity->save();
            self::applyToLead($lead, $activity);
            $lead->save();

            return $activity;
        });

        return new LeadActivityResource($activity->load('user'));
    }

    public static function applyToLead(Lead $lead, LeadActivity $activity): void
    {
        if ($activity->type !== ActivityType::Note) {
            $lead->last_contact_at = max($lead->last_contact_at, $activity->occurred_at);
        }
        if ($activity->next_follow_up_on) {
            $lead->next_follow_up_on = $activity->next_follow_up_on;
        }
        if ($activity->next_step) {
            $lead->next_action = $activity->next_step;
        }
        if ($activity->type === ActivityType::Meeting) {
            $lead->meetings_count++;
            $lead->meeting_held_on = max($lead->meeting_held_on, $activity->occurred_at->copy()->startOfDay());
        }
        if ($activity->type === ActivityType::Proposal) {
            $lead->proposal_sent_on ??= $activity->occurred_at->copy()->startOfDay();
        }
    }
}
