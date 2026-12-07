<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

class AgencyAdminUserResource extends UserResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'edit_version' => $this->resource->agencyAdminEditVersion(),
        ];
    }
}
