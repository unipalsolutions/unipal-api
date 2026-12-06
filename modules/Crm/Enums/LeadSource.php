<?php

namespace Modules\Crm\Enums;

/** Where a lead came from. `source_detail` on the lead names the campaign or agency (e.g. "Motaz Leads"). */
enum LeadSource: string
{
    case Referral = 'referral';
    case Website = 'website';
    case LinkedIn = 'linkedin';
    case ColdCall = 'cold_call';
    case Event = 'event';
    case ExistingClient = 'existing_client';
    case Partner = 'partner';
    case SocialAds = 'social_ads';
    case MarketingAgency = 'marketing_agency';
    case Other = 'other';
}
