<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Import;

use App\Modules\Inventory\Application\OpeningBalances;
use App\Platform\Access\Authorizer;
use App\Platform\Audit\AuditRecorder;
use App\Platform\Database\EoraPostgresConnection;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Import\GroupedTemplate;
use App\Platform\Import\GroupRefused;
use App\Platform\Import\ImportColumn;
use App\Platform\Import\MasterTemplate;
use App\Platform\Import\RowRules;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;

/**
 * Opening balance by Excel (doc 41 §2.3, D-143): one row per lot, coil or bundle; the rows of a plant become one opening
 * balance request, submitted in the committing user's name. All or nothing: a file with one bad row writes nothing.
 * Stock moves only when a second person approves the request on its page — never by the import.
 */
final class OpeningBalancesTemplate extends MasterTemplate implements GroupedTemplate
{
    /** Columns that must read the same on every row of a plant (the first row decides). */
    private const array HEADER = ['Cut-over date', 'Note'];

    /** Line fields as the user sees them in the file. */
    private const array FIELDS = [
        'itemId' => 'Item code', 'locationId' => 'Location code', 'qty' => 'Quantity', 'ownerCustomerId' => 'Owner customer code',
        'oldLotNo' => 'Old lot number', 'oldLotDate' => 'Old lot date',
    ];

    public function __construct(AuditRecorder $audit, Authorizer $authorizer, private readonly OpeningBalances $openings)
    {
        parent::__construct($audit, $authorizer);
    }

    public function code(): string
    {
        return 'opening_balances';
    }

    public function title(): string
    {
        return 'Opening balances';
    }

    public function mode(): string
    {
        return self::ALL_OR_NOTHING;
    }

    public function targetPermission(): string
    {
        return 'inventory.opening.create';
    }

    public function columns(): array
    {
        return [
            new ImportColumn('Plant code', true, 'Code of the plant. The rows of a plant form one opening balance request.'),
            new ImportColumn('Cut-over date', true, 'Date YYYY-MM-DD, today or earlier, in an open month. Same on every row of the plant.'),
            new ImportColumn('Note', false, 'At most 500 characters, e.g. the count sheet number. Same on every row of the plant.'),
            new ImportColumn('Item code', true, 'Code of an active raw material, consumable, semi-finished or finished item.'),
            new ImportColumn('Location code', true, 'Raw-material location for raw and semi-finished stock; FG warehouse location for finished goods.'),
            new ImportColumn('Quantity', true, 'In the item\'s base unit, above 0, at most the unit\'s decimals.'),
            new ImportColumn('Owner customer code', false, 'Only for material that belongs to a customer (lot-tracked items). Empty = company stock.'),
            new ImportColumn('Old lot number', false, 'Lot, heat or coil number on the tag, at most 60 characters (lot-tracked items).'),
            new ImportColumn('Old lot date', false, 'Date YYYY-MM-DD the old lot was made or received (lot-tracked items).'),
        ];
    }

    public function validate(EoraPostgresConnection $db, array $row, int $rowNo, array &$seen): array
    {
        $errors = RowRules::collect([
            RowRules::required($row['Item code'], 'Item code'),
            RowRules::required($row['Location code'], 'Location code'),
            RowRules::required($row['Quantity'], 'Quantity'),
            RowRules::positiveDecimal($row['Quantity'], 6, 'Quantity'),
            RowRules::maxLength($row['Note'], 500, 'Note'),
            RowRules::maxLength($row['Old lot number'], 60, 'Old lot number'),
            self::day($row['Cut-over date'], 'Cut-over date', true),
            self::day($row['Old lot date'], 'Old lot date', false),
        ]);
        $plant = null;
        $this->checkPlant($db, $row['Plant code'], $errors, $plant);
        $this->sameAsPlant($seen, strtoupper($row['Plant code']), $rowNo, $row, $errors);
        if ($errors !== [] || ! $plant instanceof stdClass) {
            return $errors;
        }
        // the plant's production day, not the calendar date: before the day starts (e.g. 06:00) it is still yesterday
        $day = $this->openings->productionDay($db, (string) $plant->id);
        foreach (['Cut-over date', 'Old lot date'] as $header) {
            if ($row[$header] !== '' && $row[$header] > $day) {
                $errors[] = "{$header}: {$day} (today's production day at this plant) or earlier.";
            }
        }
        if ($errors !== []) {
            return $errors;
        }
        $line = $this->line($db, (string) $plant->id, $row, $errors);
        if ($line === null) {
            return $errors;
        }
        foreach ($this->openings->problems($line, $this->openings->context($db, (string) $plant->id, [$line])) as $field => $message) {
            $errors[] = self::FIELDS[$field].': '.$message;
        }
        $moved = $errors === [] ? $this->openings->moved($db, (string) $plant->id, [$line]) : null;

        return $moved === null ? $errors : [...$errors, $moved['message']];
    }

    public function finalize(EoraPostgresConnection $db, array $rows): array
    {
        return [];
    }

    public function commit(EoraPostgresConnection $db, array $row): string
    {
        throw new LogicException('All-or-nothing templates commit through commitAll().');
    }

    public function commitAll(EoraPostgresConnection $db, array $rows): array
    {
        $groups = [];
        foreach ($rows as $rowNo => $row) {
            $groups[strtoupper($row['Plant code'])][$rowNo] = $row;
        }
        $ids = [];
        foreach ($groups as $code => $group) {
            $plant = (string) $this->plant($db, $code)?->id;
            $first = $group[(int) array_key_first($group)];
            $lines = [];
            foreach ($group as $row) {
                $errors = [];
                $lines[] = $this->line($db, $plant, $row, $errors) ?? throw new GroupRefused("Plant {$code}: ".($errors[0] ?? 'a row no longer fits.'));
            }
            $note = RowRules::text($first['Note']);
            $hash = hash('sha256', json_encode(['OPENING_BALANCE', $plant, $first['Cut-over date'], $note, $lines], JSON_THROW_ON_ERROR));
            try {
                $document = $this->openings->submit($db, $plant, 'ob-import-'.Str::uuid()->toString(), $first['Cut-over date'], $note, $lines, $hash)['documentId'];
            } catch (ValidationException $e) {
                throw new GroupRefused("Plant {$code}: ".collect($e->errors())->flatten()->first());
            } catch (DomainProblem $e) {
                throw new GroupRefused("Plant {$code}: ".$e->getMessage());
            }
            foreach (array_keys($group) as $rowNo) {
                $ids[$rowNo] = $document;
            }
        }

        return $ids;
    }

    /**
     * The row as an opening balance line, references resolved by code; null when a code is unknown (added to `$errors`).
     *
     * @param  array<string, string>  $row
     * @param  list<string>  $errors
     * @return array{itemId: string, locationId: string, qty: string, ownerCustomerId: ?string, oldLotNo: ?string, oldLotDate: ?string}|null
     */
    private function line(EoraPostgresConnection $db, string $plant, array $row, array &$errors): ?array
    {
        $item = $db->selectOne('select id from items where code = ?', [strtoupper($row['Item code'])]);
        $place = $db->selectOne('select id from locations where plant_id = ? and code = ?', [$plant, strtoupper($row['Location code'])]);
        $owner = $row['Owner customer code'] === '' ? null : $db->selectOne('select id from customers where code = ?', [strtoupper($row['Owner customer code'])]);
        if ($item === null) {
            $errors[] = 'Item '.strtoupper($row['Item code']).' does not exist.';
        }
        if ($place === null) {
            $errors[] = 'Location '.strtoupper($row['Location code']).' does not exist at this plant.';
        }
        if ($row['Owner customer code'] !== '' && $owner === null) {
            $errors[] = 'Customer '.strtoupper($row['Owner customer code']).' does not exist.';
        }

        if ($item === null || $place === null || ($row['Owner customer code'] !== '' && $owner === null)) {
            return null;
        }

        return [
            'itemId' => (string) $item->id,
            'locationId' => (string) $place->id,
            'qty' => $row['Quantity'],
            'ownerCustomerId' => $owner === null ? null : (string) $owner->id,
            'oldLotNo' => RowRules::text($row['Old lot number']),
            'oldLotDate' => RowRules::text($row['Old lot date']),
        ];
    }

    /** A day as YYYY-MM-DD; empty is allowed unless required. How late it may be is the plant's production day (validate). */
    private static function day(string $value, string $header, bool $required): ?string
    {
        if ($value === '') {
            return $required ? "{$header} is required." : null;
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            ? "{$header}: enter a date as YYYY-MM-DD." : null;
    }

    /**
     * Cut-over date and note read the same on every row of a plant (the first row decides).
     *
     * @param  array<string, array<string, int>>  $seen
     * @param  array<string, string>  $row
     * @param  list<string>  $errors
     */
    private function sameAsPlant(array &$seen, string $plant, int $rowNo, array $row, array &$errors): void
    {
        $fingerprint = md5(implode("\x1f", array_map(static fn (string $c) => $row[$c], self::HEADER)));
        $first = $seen['plant-row'][$plant] ?? null;
        if ($first === null) {
            $seen['plant-row'][$plant] = $rowNo;
            $seen['plant-key'][$plant.':'.$fingerprint] = $rowNo;
        } elseif (! isset($seen['plant-key'][$plant.':'.$fingerprint])) {
            $errors[] = "Plant {$plant}: Cut-over date and Note must be the same as on row {$first}.";
        }
    }
}
