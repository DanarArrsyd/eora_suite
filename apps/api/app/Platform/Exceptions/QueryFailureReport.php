<?php

declare(strict_types=1);

namespace App\Platform\Exceptions;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * A failed query in the log without its values (A5, D-159): config/database.php masks the bound values (a reset token, a
 * password hash, an e-mail address) in Laravel's message, but PostgreSQL's DETAIL repeats the row. The SQL with its placeholders, the SQLSTATE,
 * the first line of the database's message and the place in our code are enough to find the cause.
 */
final class QueryFailureReport
{
    /** A deadlock inside a nested transaction arrives as DeadlockException around the query that failed. */
    public static function log(QueryException|DeadlockException $e): void
    {
        $e = $e instanceof DeadlockException && $e->getPrevious() instanceof QueryException ? $e->getPrevious() : $e;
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
            'connection' => $e instanceof QueryException ? $e->getConnectionName() : null,
            'reason' => self::reason($e),
            'sql' => $e instanceof QueryException ? $e->getSql() : null,
            'at' => $caller,
        ]);
    }

    /** The first line only: DETAIL and CONTEXT carry values of the row. A data error (class 22) quotes its input: from quote to quote goes. */
    private static function reason(QueryException|DeadlockException $e): string
    {
        $message = $e instanceof QueryException ? $e->getPrevious()?->getMessage() ?? '' : $e->getMessage();
        $first = (string) strtok($message, "\n");

        return str_starts_with((string) $e->getCode(), '22') ? (string) preg_replace('/".*"|".*$/', '"…"', $first) : $first;
    }
}
