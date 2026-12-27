<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Solo lectura sobre la vista `users`, que en entornos con FDW proyecta
 * la foreign table `users_fdw` (postgres_fdw → BD corporativa).
 *
 * Toda consulta debe ir filtrada por usuario (p. ej. vía UserProfileRepository).
 * No admite escritura vía Eloquent; `Guarded(['*'])` deja constancia de ello.
 */
#[Table('users', keyType: 'string', incrementing: false, timestamps: false)]
#[Guarded(['*'])]
class UserFdw extends Model {}
