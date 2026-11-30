<?php

namespace App\Enums;

enum FailureReason: string
{
    // Pixelforge accepted the generation, then it failed (generation_failed, internal_error).
    case ProviderFailed = 'provider_failed';

    // Pixelforge refused the request (content policy, validation, daily limit, config errors).
    case Rejected = 'rejected';

    // We stopped retrying (busy or overloaded for too long).
    case GaveUp = 'gave_up';
}
