<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Ejecuta consultas con un límite de tiempo en PostgreSQL. Pensado para las vistas
 * remotas (FDW): si el otro servidor no responde, la petición no se queda colgada.
 */
final class StatementTimeout
{
    /**
     * @template T
     *
     * @param  callable(): T  $queries
     * @return T
     */
    public static function run(int $milliseconds, callable $queries): mixed
    {
        // Dentro de otra transacción, SET LOCAL duraría hasta el final de la exterior.
        $previous = DB::transactionLevel() > 0
            ? DB::selectOne('SHOW statement_timeout')->statement_timeout
            : null;

        return DB::transaction(function () use ($milliseconds, $queries, $previous): mixed {
            DB::statement(sprintf('SET LOCAL statement_timeout = %d', $milliseconds));
            $result = $queries();
            if ($previous !== null) {
                DB::statement("SET LOCAL statement_timeout = '{$previous}'");
            }

            return $result;
        });
    }
}
