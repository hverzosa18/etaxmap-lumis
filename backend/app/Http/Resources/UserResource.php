<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $role = $this->lguRole();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'is_super_admin' => $this->is_super_admin,
            'role' => $role?->value,
            'role_label' => $this->is_super_admin ? 'Super Admin' : $role?->label(),
            'permissions' => $this->lguPermissions(),
            'lgu' => $this->lgu ? [
                'id' => $this->lgu->id,
                'name' => $this->lgu->name,
                'type' => $this->lgu->type,
                'province' => $this->lgu->province,
                'region' => $this->lgu->region,
                'psgc_code' => $this->lgu->psgc_code,
                'office_name' => $this->lgu->office_name,
                'logo_url' => $this->lgu->logoUrl(),
            ] : null,
        ];
    }
}
