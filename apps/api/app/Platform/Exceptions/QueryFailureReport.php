<?php

declare(strict_types=1);

namespace App\Platform\Exceptions;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * A failed query in the log without its values (A5, D-159): Laravel's message repeats every bound value (a reset token, a
 * password hash, an e-mail address) and PostgreSQL's DETAIL repeats the row. The SQL with its placeholders, the SQLSTATE,
 * the first line of the database's message and the place in our code are enough to find the cause.
 */
final class QueryFailureReport
{
    public static function log(QueryException $e): void
    {
        $caller = null;
        foreach ($e->getTrace() as $frame) {
            $file = $frame['file'] ?? '';
            if (str_starts_with($file, app_path()) && ! str_contains($file, '/Platform/Database/')) {
                $caller = substr($file, strlen(base_path()) + 1).':'.($frame['line'] ?? 0);
                break;
            }
        }
        Log::error('query_failed', [
            'sqlstate' => (string) $e->getCode(),
            'connection' => $e->getConnectionName(),
            'reason' => self::reason($e),
            'sql' => $e->getSql(),
            'at' => $caller,
        ]);
    }

    /** The first line only: DETAIL and CONTEXT carry values of the row. A data error (class 22) quotes its input: cut there. */
    private static function reason(QueryException $e): string
    {
        $first = (string) strtok($e->getPrevious()?->getMessage() ?? '', "\n");

        return str_starts_with((string) $e->getCode(), '22') ? (string) strtok($first, '"') : $first;
    }
}
