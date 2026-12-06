<?php

namespace Modules\Crm\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Enums\LeadStage;
use Modules\Crm\Http\Requests\ClientRequest;
use Modules\Crm\Http\Resources\ClientResource;
use Modules\Crm\Models\Client;
use Modules\Crm\Models\Lead;
use Modules\Identity\Enums\Ability;
use Modules\Identity\Models\Company;

class ClientController
{
    public function index(Request $request, Company $company): AnonymousResourceCollection
    {
        $request->user()->authorizeIn($company, Ability::CrmView);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'client_group' => ['nullable', 'string', 'max:150'],
            'expiring_within_days' => ['nullable', 'integer', 'between:0,365'],
        ]);

        $clients = Client::where('company_id', $company->id)
            ->with(['owner', 'company'])
            ->when($filters['search'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q
                ->whereLike('name', "%{$term}%")
                ->orWhereLike('contact_name', "%{$term}%")
                ->orWhereLike('trade_licence_no', "%{$term}%")))
            ->when($filters['client_group'] ?? null, fn ($q, $group) => $q->where('client_group', $group))
            ->when(isset($filters['expiring_within_days']), fn ($q) => $q->expiringBy(today()->addDays((int) $filters['expiring_within_days'])))
            ->orderBy('name')
            ->paginate(50);

        return ClientResource::collection($clients);
    }

    public function store(ClientRequest $request, Company $company): ClientResource
    {
        $client = new Client($request->validated());
        $client->company()->associate($company);
        $client->owner_id ??= $request->user()->id;
        $client->save();

        return new ClientResource($client->load('owner', 'company'));
    }

    public function show(Request $request, Company $company, Client $client): ClientResource
    {
        $request->user()->authorizeIn($company, Ability::CrmView);

        return new ClientResource($client->load('owner', 'company'));
    }

    public function update(ClientRequest $request, Company $company, Client $client): ClientResource
    {
        $client->update($request->validated());

        return new ClientResource($client->load('owner', 'company'));
    }

    public function destroy(Request $request, Company $company, Client $client): Response
    {
        $request->user()->authorizeIn($company, Ability::CrmManage);
        $client->delete();

        return response()->noContent();
    }

    /** Marks the lead won and opens its client record, carrying over what the BD already knows. */
    public function convert(Request $request, Company $company, Lead $lead): ClientResource
    {
        $request->user()->authorizeIn($company, Ability::CrmManage);

        $client = DB::transaction(function () use ($company, $lead) {
            if ($lead->stage !== LeadStage::Won) {
                $lead->update(['stage' => LeadStage::Won]);
            }

            if ($lead->client) {
                return $lead->client;
            }
            $client = new Client([
                'owner_id' => $lead->owner_id,
                'name' => $lead->organization_name ?: $lead->contact_name,
                'is_vic' => $lead->is_vic,
                'contact_name' => $lead->contact_name,
                'email' => $lead->email,
                'phone' => $lead->phone,
                'services' => $lead->services,
                'client_group' => $lead->client_group,
                'engagement_started_on' => today(),
            ]);
            $client->company()->associate($company);
            $client->lead()->associate($lead);
            $client->save();

            return $client;
        });

        return new ClientResource($client->load('owner', 'company'));
    }
}
