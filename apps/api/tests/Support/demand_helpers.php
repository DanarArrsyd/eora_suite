<?php

declare(strict_types=1);

use App\Platform\Database\EoraPostgresConnection;

/* Demand tests: customers and their part mappings on top of rcFixture. */

/** Customers OEM-A / OEM-B with customer part mappings of the finished item and of a raw item. */
function soFixture(array $t): array
{
    return rcRun($t, function (EoraPostgresConnection $db) use ($t) {
        $customer = fn (string $code) => (string) $db->selectOne('insert into customers (tenant_id, code, name) values (?, ?, ?) returning id', [$t['tenant'], $code, "Customer {$code}"])->id;
        $oemA = $customer('OEM-A');
        $oemB = $customer('OEM-B');
        $fg = (string) $db->selectOne("select id from items where code = 'FG-1'")->id;
        $coil = (string) $db->selectOne("select id from items where code = 'COIL-1'")->id;
        $map = fn (string $c, string $item, string $part) => (string) $db->selectOne(
            "insert into customer_items (tenant_id, customer_id, item_id, customer_part_no, effective_from) values (?, ?, ?, ?, '2026-01-01') returning id",
            [$t['tenant'], $c, $item, $part],
        )->id;

        return ['oemA' => $oemA, 'oemB' => $oemB, 'partA' => $map($oemA, $fg, 'A-77101'), 'partB' => $map($oemB, $fg, 'B-552'), 'rawPart' => $map($oemA, $coil, 'A-COIL')];
    });
}
