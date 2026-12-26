<?php

namespace App\Support;

use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * A database transaction that takes row locks (stock, sales, credits). When two registers lock the same rows in a
 * different order the database makes one of them lose; everything it did is undone, so the work is simply run again.
 *
 * The work must be safe to repeat: only database writes, reading again whatever it locks. Anything that leaves the
 * database (Factus, e-mails) goes after it, never inside.
 */
final class LockedTransaction
{
    use DetectsConcurrencyErrors;

    public const BUSY_MESSAGE = 'Otra persona estaba guardando lo mismo al mismo tiempo. No se guardó nada: inténtalo de nuevo.';

    private const ATTEMPTS = 3;

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws RuntimeException with a message meant for the user, never the SQL
     */
    public static function run(Closure $work): mixed
    {
        try {
            return DB::transaction($work, self::ATTEMPTS);
        } catch (PDOException $e) {
            report($e);

            throw new RuntimeException(
                self::isConcurrencyError($e) ? self::BUSY_MESSAGE : 'No se pudo guardar por un error de la base de datos. No se guardó nada: inténtalo de nuevo.',
                previous: $e,
            );
        }
    }

    public static function isConcurrencyError(Throwable $e): bool
    {
        return (new self)->causedByConcurrencyError($e);
    }
}
