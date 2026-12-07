<?php

declare(strict_types=1);

namespace App\Modules\Production\Application;

use App\Platform\Audit\AuditRecorder;
use App\Platform\Calendar\BusinessCalendar;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantTransaction;
use DateTimeImmutable;

/**
 * S-6 (doc 38, D-138): a released SPK the planner did not close is closed by the system once its production day is over
 * by 24 h — when the plant's current production date is two or more days after the SPK's date. The system actor is
 * recorded as the closer and the close is audited; the database guard allows it only for such an SPK.
 */
final readonly class SpkAutoClose
{
    public function __construct(
        private TenantTransaction $transaction,
        private BusinessCalendar $calendar,
        private AuditRecorder $audit,
    ) {}

    /** @return list<string> the ids of the SPKs closed in the tenant */
    public function closeDue(string $tenant, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable;

        return $this->transaction->run(TenantContext::system($tenant), function (EoraPostgresConnection $db) use ($now): array {
            $closed = [];
            $today = [];
            // the database guard's bound, in the time zone of the plant's business calendar in force: never today's or yesterday's plan there
            foreach ($db->select("select h.id, h.plant_id, h.production_date::text as production_date from spk_headers h
                                   where h.status = 'RELEASED' and h.production_date <= (now() at time zone eora_plant_calendar_zone(h.tenant_id, h.plant_id))::date - 2
                                   order by h.production_date, h.id for update skip locked") as $h) {
                $plant = (string) $h->plant_id;
                $today[$plant] ??= $this->calendar->resolve($db, $plant, $now)->productionDate;
                $over = (new DateTimeImmutable((string) $h->production_date))->modify('+2 day')->format('Y-m-d');
                if ($today[$plant] < $over) {
                    continue;
                }
                $before = (array) $db->selectOne('select * from spk_headers where id = ?', [$h->id]);
                if ($db->update("update spk_headers set status = 'CLOSED', closed_by = (select c.actor from ctx_api.context() c), closed_at = now()
                                  where id = ? and status = 'RELEASED'", [$h->id]) === 1) {
                    $this->audit->record($db, 'spk.auto_closed', 'spk', (string) $h->id, $before,
                        (array) $db->selectOne('select * from spk_headers where id = ?', [$h->id]), ['rule' => 'S-6'], $plant);
                    $closed[] = (string) $h->id;
                }
            }

            return $closed;
        });
    }
}
