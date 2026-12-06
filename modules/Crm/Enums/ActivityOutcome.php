<?php

namespace Modules\Crm\Enums;

enum ActivityOutcome: string
{
    case Positive = 'positive';
    case Neutral = 'neutral';
    case Negative = 'negative';
    case NoResponse = 'no_response';
    case Won = 'won';
    case Lost = 'lost';
}
