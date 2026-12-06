<?php

namespace Modules\Crm\Enums;

enum LostReason: string
{
    case Price = 'price';
    case NoResponse = 'no_response';
    case Competitor = 'competitor';
    case NotAFit = 'not_a_fit';
    case Timing = 'timing';
    case Cancelled = 'cancelled';
    /** Imported from the legacy tracker without a reason. */
    case NotRecorded = 'not_recorded';
    case Other = 'other';
}
