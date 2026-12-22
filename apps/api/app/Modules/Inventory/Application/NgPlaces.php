<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Application;

use App\Platform\Database\EoraPostgresConnection;
use Illuminate\Validation\ValidationException;

/**
 * Where NG goods go (D-165, doc 54 W-2): goods to rework into the repair area, rejected goods into the NG area. Both are
 * NG_AREA locations; the repair area is the one whose code starts with REPAIR (e.g. REPAIR-01). A plant without one keeps
 * both in its NG area.
 */
final class NgPlaces
{
    /** The chosen place, else the plant's first repair area, else where its rejected goods go. */
    public static function rework(EoraPostgresConnection $db, string $plant, ?string $id, ?string $ngId): string
    {
        if ($id !== null) {
            return self::chosen($db, $plant, $id, 'reworkLocationId');
        }
        $repair = $db->selectOne("select id from locations where plant_id = ? and location_type = 'NG_AREA' and status = 'ACTIVE' and code like 'REPAIR%' order by code limit 1 for share", [$plant]);

        return $repair !== null ? (string) $repair->id : self::reject($db, $plant, $ngId);
    }

    /** The chosen place, else the plant's first NG area that is not a repair area. */
    public static function reject(EoraPostgresConnection $db, string $plant, ?string $id): string
    {
        if ($id !== null) {
            return self::chosen($db, $plant, $id, 'ngLocationId');
        }
        $ng = $db->selectOne("select id from locations where plant_id = ? and location_type = 'NG_AREA' and status = 'ACTIVE' and code not like 'REPAIR%' order by code limit 1 for share", [$plant]);

        return (string) ($ng ?? throw ValidationException::withMessages(['ngLocationId' => 'Choose an active NG_AREA location of this plant.']))->id;
    }

    private static function chosen(EoraPostgresConnection $db, string $plant, string $id, string $field): string
    {
        $row = $db->selectOne("select id from locations where id = ? and plant_id = ? and location_type = 'NG_AREA' and status = 'ACTIVE' for share", [strtolower($id), $plant]);

        return (string) ($row ?? throw ValidationException::withMessages([$field => 'Choose an active NG_AREA location of this plant.']))->id;
    }
}
