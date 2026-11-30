<?php

namespace App\Billing;

use App\Support\Nano;
use Brick\Math\RoundingMode;
use RuntimeException;

final class InsufficientCredits extends RuntimeException
{
    public function __construct(
        public readonly int $balanceNano,
        public readonly int $neededNano,
    ) {
        parent::__construct(sprintf(
            'Not enough credits: this needs up to %s and your balance is %s.',
            // Round the need up and the balance down, so the message never
            // suggests the user has enough when they don't.
            Nano::display($neededNano, RoundingMode::Ceiling),
            Nano::display($balanceNano, RoundingMode::Floor),
        ));
    }
}
