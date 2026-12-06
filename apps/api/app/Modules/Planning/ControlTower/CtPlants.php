<?php

declare(strict_types=1);

namespace App\Modules\Planning\ControlTower;

use App\Platform\Query\Field;
use App\Platform\Query\QueryDefinition;

/**
 * The plants a Control Tower reader sees (not a published resource): its scope predicate limits the overview's direct
 * ledger reads (stock by status, Pending QC aging) exactly as the `ct.*` lists are limited.
 */
final class CtPlants extends QueryDefinition
{
    public function resource(): string
    {
        return 'ct.plants';
    }

    public function permission(): string
    {
        return 'planning.control_tower.view';
    }

    public function from(): string
    {
        return 'plants p';
    }

    public function fields(): array
    {
        return [new Field('id', 'p.id', Field::UUID)];
    }

    public function idColumn(): string
    {
        return 'p.id';
    }

    public function plantColumn(): string
    {
        return 'p.id';
    }

    public function companyColumn(): string
    {
        return 'p.company_id';
    }

    public function defaultSort(): array
    {
        return [['id', false]];
    }
}
