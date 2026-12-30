<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * No se han podido leer los permisos de un usuario: no es lo mismo que no tenerlos.
 */
class PermissionsUnavailableException extends ServiceUnavailableHttpException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(message: __('auth.permissions_unavailable'), previous: $previous);
    }
}
