<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\Access\Authorizable;

/**
 * Mapea la vista FDW 'users' → odoo.v_app_users (read-only).
 * PK = `id` = `res_users.oauth_uid` de Odoo, que es el `sub` del token de
 * Keycloak (D26 R4; no `keycloak_user_id`). Sin timestamps ni password local.
 *
 * `Hidden`: campos PII que no deben salir en serialización accidental
 * (toArray()/toJson()). Los Resources que necesiten un campo lo acceden
 * explícitamente; esto solo evita fugas no intencionadas de PII.
 */
#[Table(keyType: 'string', incrementing: false, timestamps: false)]
#[Fillable([
    'id',
    'email',
    'name',
    'first_name',
    'last_name',
    'username',
    'employee_id',
    'dni',
    'employee_type',
    'is_active',
])]
#[Hidden([
    'dni',
    'employee_id',
    'employee_type',
])]
class User extends Model implements \Illuminate\Contracts\Auth\Access\Authorizable, AuthenticatableContract
{
    use Authenticatable, Authorizable, HasFactory;

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
