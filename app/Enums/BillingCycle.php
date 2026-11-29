<?php

namespace App\Enums;

enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Semiannual = 'semiannual';
    case Annual = 'annual';
    case Lifetime = 'lifetime';
    case OneTime = 'one_time';
    case Custom = 'custom';
}
