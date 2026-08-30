<?php

namespace App\Models;

use Database\Factories\UserRolesFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UserRole extends Model
{
    /** @use HasFactory<UserRolesFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'role_id',
    ];
}
