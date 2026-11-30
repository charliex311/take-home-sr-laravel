<?php

namespace App\Enums;

enum CreditType: string
{
    case Purchase = 'purchase';
    case Hold = 'hold';
    case HoldRelease = 'hold_release';
    case Charge = 'charge';
}
