<?php

namespace Modules\Crm\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Enums\LeadStage;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\LeadActivity;
use Modules\Identity\Enums\Ability;
use Modules\Identity\Http\Resources\UserResource;
use Modules\Identity\Models\Company;

class PipelineController
{
    /** The sheet's Dashboard tab: totals per stage, overall figures and one row per BD. */
    public function __invoke(Request $request, Company $company): JsonResponse
    {
        $request->user()->authorizeIn($company, Ability::CrmView);
        $leads = fn () => Lead::where('company_id', $company->id);
        $open = LeadStage::openValues();

        $rows = $leads()
            ->selectRaw('stage, count(*) as leads, coalesce(sum(proposal_value), 0) as value, coalesce(sum(proposal_value * probability / 100.0), 0) as weighted')
            ->groupBy('stage')
            ->get()
            ->keyBy(fn (Lead $row) => $row->stage->value);

        $stages = array_map(fn (LeadStage $stage) => [
            'stage' => $stage->value,
            'leads' => (int) ($rows[$stage->value]->leads ?? 0),
            'value' => round((float) ($rows[$stage->value]->value ?? 0), 2),
            'weighted_value' => round((float) ($rows[$stage->value]->weighted ?? 0), 2),
        ], LeadStage::cases());

        $openStages = array_filter($stages, fn ($s) => in_array($s['stage'], $open, true));
        $staleBefore = fn (int $days) => now()->subDays($days);
        $stale = fn (int $days) => $leads()->whereIn('stage', $open)
            ->where(fn ($q) => $q->where('last_contact_at', '<', $staleBefore($days))
                ->orWhere(fn ($q) => $q->whereNull('last_contact_at')->where('created_at', '<', $staleBefore($days))))
            ->count();

        $weekStart = now()->subDays(7);
        $activities = LeadActivity::query()->whereHas('lead', fn ($q) => $q->where('company_id', $company->id));

        return response()->json([
            'currency' => 'AED',
            'stages' => $stages,
            'total_leads' => array_sum(array_column($stages, 'leads')),
            'open_leads' => array_sum(array_column($openStages, 'leads')),
            'won_leads' => (int) ($rows['won']->leads ?? 0),
            'won_value' => round((float) ($rows['won']->value ?? 0), 2),
            'pipeline_value' => round(array_sum(array_column($openStages, 'value')), 2),
            'weighted_forecast' => round(array_sum(array_column($openStages, 'weighted_value')), 2),
            'follow_ups_due' => $leads()->whereIn('stage', $open)->whereDate('next_follow_up_on', '<=', today())->count(),
            'stale_14' => $stale(14),
            'stale_30' => $stale(30),
            'unassigned' => $leads()->whereIn('stage', $open)->whereNull('owner_id')->count(),
            'activities_last_7_days' => (clone $activities)->where('occurred_at', '>=', $weekStart)->count(),
            'by_owner' => $this->byOwner($company, $open, $weekStart),
        ]);
    }

    /** @param list<string> $open */
    private function byOwner(Company $company, array $open, $weekStart): array
    {
        $openList = "'".implode("','", $open)."'";
        $leadRows = Lead::where('company_id', $company->id)
            ->whereNotNull('owner_id')
            ->groupBy('owner_id')
            ->selectRaw("owner_id, count(*) as total,
                sum(case when stage in ($openList) then 1 else 0 end) as open,
                sum(case when stage = 'won' then 1 else 0 end) as won,
                coalesce(sum(case when stage = 'won' then proposal_value else 0 end), 0) as won_value,
                coalesce(sum(case when stage in ($openList) then proposal_value * probability / 100.0 else 0 end), 0) as weighted,
                sum(case when stage in ($openList) and next_follow_up_on <= ? then 1 else 0 end) as due", [today()->toDateString()])
            ->get()
            ->keyBy('owner_id');

        $activityRows = DB::table('lead_activities')
            ->join('leads', 'leads.id', '=', 'lead_activities.lead_id')
            ->where('leads.company_id', $company->id)
            ->where('lead_activities.occurred_at', '>=', $weekStart)
            ->whereNotNull('lead_activities.user_id')
            ->groupBy('lead_activities.user_id')
            ->selectRaw('lead_activities.user_id, count(*) as activities')
            ->pluck('activities', 'user_id');

        // Group owners and admins can own leads without being members of this company, so go by the data.
        $ids = $leadRows->keys()->merge($activityRows->keys())->unique();

        return User::whereIn('id', $ids)->orderBy('name')->get()
            ->map(fn ($user) => [
                'user' => new UserResource($user),
                'leads' => (int) ($leadRows[$user->id]->total ?? 0),
                'open_leads' => (int) ($leadRows[$user->id]->open ?? 0),
                'won_leads' => (int) ($leadRows[$user->id]->won ?? 0),
                'won_value' => round((float) ($leadRows[$user->id]->won_value ?? 0), 2),
                'weighted_forecast' => round((float) ($leadRows[$user->id]->weighted ?? 0), 2),
                'follow_ups_due' => (int) ($leadRows[$user->id]->due ?? 0),
                'activities_last_7_days' => (int) ($activityRows[$user->id] ?? 0),
            ])
            ->values()
            ->all();
    }
}
