<?php

declare(strict_types=1);

namespace App\Modules\Production\Http;

use App\Modules\Production\Application\CountDifferences;
use App\Modules\Production\Queries\CountDifferencesQuery;
use App\Platform\Access\Authorizer;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Http\Concurrency;
use App\Platform\Http\MasterWrites;
use App\Platform\Query\QueryRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Production → count differences (A22, D-173 (7), doc 58 P-16): the list is the query resource `production.count_differences`;
 * here production fills in why pieces were not found, whenever it knows. It changes no stock and works after the work order
 * is closed.
 */
final class CountDifferenceController
{
    use MasterWrites;

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditRecorder $audit,
        private readonly QueryRunner $rows,
    ) {}

    /** Fill in or correct the cause (`production.posting.post`, If-Match). */
    public function update(Request $request, string $difference): JsonResponse
    {
        $data = $request->validate([
            'cause' => ['required', Rule::in(CountDifferences::CAUSES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $expected = Concurrency::expectedVersion($request);
        $db = $this->db();
        $this->authorizer->requireAnywhere($db, 'production.posting.post');
        $id = $this->existing($db, 'count_differences', $difference);
        // a difference of a reversed document is gone from the list, and from here
        $row = $db->selectOne("select c.plant_id from count_differences c join inventory_documents d on d.id = c.document_id and d.status = 'POSTED' where c.id = ?", [$id])
            ?? throw new NotFoundHttpException;
        $this->authorizer->authorize($db, 'production.posting.post', $this->plantScope($db, (string) $row->plant_id));
        $before = $this->state($db, 'count_differences', $id);
        if ($db->update('update count_differences set cause = ?, note = ?, cause_by = (select c.actor from ctx_api.context() c), cause_at = now() where id = ? and version = ?',
            [$data['cause'], self::optionalText($data['note'] ?? null), $id, $expected]) === 0) {
            throw Concurrency::conflict();
        }
        $this->audit->record($db, 'count_difference.explained', 'count_difference', $id, $before, $this->state($db, 'count_differences', $id), ['cause' => $data['cause']], (string) $row->plant_id);

        return $this->respond($db, new CountDifferencesQuery, $id);
    }
}
