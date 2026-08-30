<?php

namespace App\Models;

use Database\Factories\RolePermissionsFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RolePermission extends Model
{
    /** @use HasFactory<RolePermissionsFactory> */
    use HasFactory, HasUuids;
}
