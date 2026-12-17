<?php

declare(strict_types=1);

namespace App\Platform\Bulk;

/**
 * The lists that act on many rows at once (A18, doc 55 D-166 M-1/M-2) and what each row action runs.
 *
 * A target names the list (its query resource: the same filters, scope and order as the screen), the record each row
 * acts on (`id`, `version`, `status` read from that list's FROM — a routing acts on its pending version), the table that
 * record lives in, its name in the answer (`label`), and per bulk action the named route(s) it runs, in order, exactly as a single action would
 * (`submit_approve` and `submit_release` are the Supervisor's one step in single-operator mode, D-167 S-3). `reason`
 * marks actions that need one reason for every row.
 */
final class BulkTargets
{
    private const array VERSION_ACTIONS = ['submit', 'approve', 'reject', 'withdraw', 'submit_approve'];

    /** @var array<string, array{table: string, id: string, version: string, status: string, label: string, routes: string, actions: array<string, list<string>>}> */
    private const array TARGETS = [
        'planning.bom_versions' => [
            'table' => 'bom_versions', 'label' => "i.code || ' version ' || v.version_no", 'id' => 'v.id', 'version' => 'v.version', 'status' => 'v.status', 'routes' => 'v1.planning.bom-versions',
            'actions' => ['submit' => ['submit'], 'approve' => ['approve'], 'reject' => ['reject'], 'withdraw' => ['withdraw'], 'submit_approve' => ['submit', 'approve']],
        ],
        'planning.routings' => [
            'label' => "r.routing_code || ' ' || i.code || ' version ' || pend.version_no",
            // a routing row acts on its version waiting for a step (Draft or Submitted)
            'table' => 'routing_versions', 'id' => 'pend.id', 'version' => '(select rv.version from routing_versions rv where rv.id = pend.id)', 'status' => 'pend.status',
            'routes' => 'v1.planning.routing-versions',
            'actions' => ['submit' => ['submit'], 'approve' => ['approve'], 'reject' => ['reject'], 'withdraw' => ['withdraw'], 'submit_approve' => ['submit', 'approve']],
        ],
        'planning.routing_versions' => [
            'label' => "r.routing_code || ' ' || i.code || ' version ' || v.version_no",
            'table' => 'routing_versions', 'id' => 'v.id', 'version' => 'v.version', 'status' => 'v.status', 'routes' => 'v1.planning.routing-versions',
            'actions' => ['submit' => ['submit'], 'approve' => ['approve'], 'reject' => ['reject'], 'withdraw' => ['withdraw'], 'submit_approve' => ['submit', 'approve']],
        ],
        'planning.bom_routing_maps' => [
            'label' => "i.code || ' map ' || m.map_revision",
            'table' => 'bom_routing_maps', 'id' => 'm.id', 'version' => 'm.version', 'status' => 'm.status', 'routes' => 'v1.planning.bom-routing-maps',
            'actions' => ['submit' => ['submit'], 'approve' => ['approve'], 'reject' => ['reject'], 'withdraw' => ['withdraw'], 'submit_approve' => ['submit', 'approve']],
        ],
        'planning.item_weights' => [
            'label' => "i.code || ' version ' || w.version_no",
            'table' => 'item_weights', 'id' => 'w.id', 'version' => 'w.version', 'status' => 'w.status', 'routes' => 'v1.planning.item-weights',
            'actions' => ['submit' => ['submit'], 'approve' => ['validate'], 'reject' => ['reject'], 'withdraw' => ['withdraw'], 'submit_approve' => ['submit', 'validate']],
        ],
        'planning.conversion_profile_versions' => [
            'label' => "i.code || ' version ' || v.version_no",
            'table' => 'conversion_profile_versions', 'id' => 'v.id', 'version' => 'v.version', 'status' => 'v.status', 'routes' => 'v1.planning.conversion-profile-versions',
            'actions' => ['submit' => ['submit'], 'approve' => ['validate'], 'reject' => ['reject'], 'withdraw' => ['withdraw'], 'submit_approve' => ['submit', 'validate']],
        ],
        'planning.work_orders' => [
            'label' => "coalesce(w.wo_no, 'Draft') || ' ' || i.code",
            'table' => 'work_orders', 'id' => 'w.id', 'version' => 'w.version', 'status' => 'w.status', 'routes' => 'v1.planning.work-orders',
            'actions' => ['submit' => ['submit'], 'release' => ['release'], 'return' => ['return'], 'withdraw' => ['withdraw'], 'cancel' => ['cancel'],
                'submit_release' => ['submit', 'release']],
        ],
    ];

    /** Actions that need one reason for all rows (D-166 M-2). */
    public const array REASONED = ['reject', 'return', 'cancel'];

    /** Actions that decide someone's work: one step-up code for the whole call (D-166 M-3, D-158). */
    public const array DECIDING = ['approve', 'reject', 'release', 'return', 'submit_approve', 'submit_release'];

    /** At most this many rows per call (D-166 M-1). */
    public const int MAX_ROWS = 500;

    /** @return array{table: string, id: string, version: string, status: string, label: string, routes: string, actions: array<string, list<string>>}|null */
    public static function of(string $resource): ?array
    {
        return self::TARGETS[$resource] ?? null;
    }

    /** @return list<string> */
    public static function resources(): array
    {
        return array_keys(self::TARGETS);
    }

    /** @return list<string> every bulk action name */
    public static function actions(): array
    {
        return array_values(array_unique([...self::VERSION_ACTIONS, 'release', 'return', 'cancel', 'submit_release']));
    }
}
