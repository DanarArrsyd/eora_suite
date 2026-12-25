<?php

declare(strict_types=1);

namespace App\Modules\Planning\Routing;

use App\Platform\Audit\AuditRecorder;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Messages\Message;
use stdClass;

/**
 * The semi-finished item each counted process of a routing makes (A22, D-173, doc 58 P-2, P-10): `<ID PART>-<step key>`,
 * lot-controlled, in the part's unit. A process with `Count point` = NO makes none: its pieces are reported at the next
 * counted process, which is at the same work center. The last process makes the part itself.
 */
final readonly class StageItems
{
    public function __construct(private AuditRecorder $audit) {}

    /** Whether work orders released now keep stock per process; off until the planning and screens of A22 are in. */
    public static function enabled(): bool
    {
        return (bool) config('eora.process_stages');
    }

    /**
     * The counted operations of a version in routing order; none for a routing with one operation or a paired output, which
     * have no stock between processes. An operation without a step key is `OP<sequence>`; a version approved before keys had
     * to differ gets its sequence behind a repeated key.
     *
     * @return list<stdClass> id, op_seq, work_center_id, key
     */
    public static function counted(EoraPostgresConnection $db, string $version): array
    {
        $ops = $db->select(
            'select o.id, o.op_seq, o.work_center_id, o.step_key, o.is_count_point, v.paired_item_id
               from routing_operations o join routing_versions v on v.id = o.routing_version_id where o.routing_version_id = ? order by o.op_seq',
            [$version],
        );
        if (count($ops) < 2 || $ops[0]->paired_item_id !== null) {
            return [];
        }
        $out = [];
        $keys = [];
        foreach ($ops as $i => $op) {
            $next = $ops[$i + 1] ?? null;
            // without a count its pieces must be where the next process reports them
            if ($next !== null && ! $op->is_count_point && $next->work_center_id === $op->work_center_id) {
                continue;
            }
            $key = $op->step_key ?? 'OP'.$op->op_seq;
            if (isset($keys[$key])) {
                $key .= $op->op_seq;
            }
            $keys[$key] = true;
            $out[] = (object) ['id' => (string) $op->id, 'op_seq' => (int) $op->op_seq, 'work_center_id' => (string) $op->work_center_id, 'key' => (string) $key];
        }

        return $out;
    }

    /**
     * What each counted operation makes, by code: the item it has, or before the approval the one it will get; the last one
     * makes the part. Nothing for a routing without stock between its processes.
     *
     * @return array<string, string> routing operation id => item code
     */
    public static function codes(EoraPostgresConnection $db, string $version): array
    {
        $ops = self::enabled() ? self::counted($db, $version) : [];
        if ($ops === []) {
            return [];
        }
        $part = $db->selectOne('select i.id, i.code from items i join routings r on r.item_id = i.id join routing_versions v on v.routing_id = r.id where v.id = ?', [$version]);
        $known = array_column($db->select('select g.step_key, i.code from item_stages g join items i on i.id = g.stage_item_id where g.item_id = ?', [$part->id]), 'code', 'step_key');
        $last = count($ops) - 1;
        $out = [];
        foreach ($ops as $i => $op) {
            $out[(string) $op->id] = $i === $last ? (string) $part->code : (string) ($known[$op->key] ?? "{$part->code}-{$op->key}");
        }

        return $out;
    }

    /**
     * The item of every counted operation but the last, made when it does not exist yet; the same step of a later version
     * gives the same item.
     *
     * @return array<string, string> routing operation id => item id
     */
    public function ensure(EoraPostgresConnection $db, string $version): array
    {
        $ops = self::counted($db, $version);
        array_pop($ops);
        if ($ops === []) {
            return [];
        }
        // one after the other per part: two versions or work orders at once make each item once
        $part = $db->selectOne(
            'select i.id, i.code, i.name, i.base_uom_id from items i where i.id = (select r.item_id from routings r join routing_versions v on v.routing_id = r.id where v.id = ?) for no key update',
            [$version],
        );
        $out = [];
        foreach ($ops as $op) {
            $known = $db->selectOne('select stage_item_id from item_stages where item_id = ? and step_key = ?', [$part->id, $op->key]);
            $out[(string) $op->id] = $known === null ? $this->make($db, $part, (string) $op->key) : (string) $known->stage_item_id;
        }

        return $out;
    }

    private function make(EoraPostgresConnection $db, stdClass $part, string $key): string
    {
        $code = "{$part->code}-{$key}";
        if (strlen($code) > 40) {
            throw DomainProblem::because(409, 'STAGE_ITEM_CODE_TAKEN', Message::of('stage.codeTooLong', ['code' => $code]));
        }
        if ($db->selectOne('select 1 as ok from items where code = ?', [$code]) !== null) {
            throw DomainProblem::because(409, 'STAGE_ITEM_CODE_TAKEN', Message::of('stage.codeTaken', ['code' => $code]));
        }
        $id = (string) $db->selectOne(
            "insert into items (tenant_id, code, name, item_type, base_uom_id, lot_controlled, inspection_required, incoming_release_required)
             values ((select c.tenant from ctx_api.context() c), ?, ?, 'SEMI_FINISHED', ?, true, false, false) returning id",
            [$code, mb_substr("{$part->name} ({$key})", 0, 200), $part->base_uom_id],
        )->id;
        $this->audit->record($db, 'item.created', 'item', $id, null, (array) $db->selectOne('select * from items where id = ?', [$id]),
            ['code' => $code, 'itemType' => 'SEMI_FINISHED', 'source' => 'routing']);
        $db->insert('insert into item_stages (tenant_id, item_id, step_key, stage_item_id) values ((select c.tenant from ctx_api.context() c), ?, ?, ?)', [$part->id, $key, $id]);

        return $id;
    }
}
