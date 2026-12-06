<?php

namespace App\Policies;

use App\Models\AccessRequest;
use App\Models\User;

class AccessRequestPolicy
{
    public function decide(User $user, AccessRequest $accessRequest): bool
    {
        return $user->isAgencyAdmin()
            && $user->isActive()
            && $user->agency_id !== null
            && $accessRequest->agency_id !== null
            && (int) $accessRequest->agency_id === (int) $user->agency_id
            && $accessRequest->research !== null
            && ! $accessRequest->research->trashed()
            && (int) $accessRequest->research->agency_id === (int) $user->agency_id;
    }
}
