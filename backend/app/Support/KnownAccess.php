<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Lo que ya se ha averiguado, para todo un listado a la vez, sobre el acceso de un usuario a un
 * documento o plantilla. Las políticas lo aceptan para no repetir la consulta en cada fila.
 */
final readonly class KnownAccess
{
    public function __construct(
        public bool $isVisible,
        public bool $isPublished,
        /** Solo documentos: {@see DocumentAcademicContextMatcher}. */
        public bool $isInAcademicContext = false,
    ) {}
}
