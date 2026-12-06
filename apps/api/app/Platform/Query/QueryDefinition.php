<?php

declare(strict_types=1);

namespace App\Platform\Query;

use App\Platform\Access\Scope;
use App\Platform\Export\ExportColumn;
use stdClass;

/**
 * Declarative list resource (ADR-0008, doc 24 §3): grid, schema and (later) export run the same definition, so they
 * can never disagree. Row scope is applied here, never by callers: tenant isolation by RLS, data scope by the
 * caller's view-permission scopes over the declared plant/company columns. No mutations.
 */
abstract class QueryDefinition
{
    /** Resource name in the URL, e.g. `core.plants`. */
    abstract public function resource(): string;

    /** View permission; its scopes limit the rows. */
    abstract public function permission(): string;

    /**
     * Every permission that reads this list; the rows are those inside any of their scopes (e.g. an approver reads the
     * requests it decides without the requesters' view permission).
     *
     * @return non-empty-list<string>
     */
    public function permissions(): array
    {
        return [$this->permission()];
    }

    /**
     * Permissions the reader must also hold, each limiting the rows to its own scopes (an AND with permissions()): e.g.
     * a Control Tower list of demand also needs the demand view permission, so the list, its export and the overview
     * card it feeds follow the same policy (D-146 D-6).
     *
     * @return list<string>
     */
    public function alsoRequires(): array
    {
        return [];
    }

    /** FROM clause (with joins) in trusted SQL; every table is tenant-owned and under forced RLS. */
    abstract public function from(): string;

    /** @return list<Field> */
    abstract public function fields(): array;

    /** Unique row id expression, appended to every sort as the stable tiebreaker. */
    abstract public function idColumn(): string;

    /**
     * Default sort as `[fieldKey, descending]` pairs.
     *
     * @return list<array{0: string, 1: bool}>
     */
    abstract public function defaultSort(): array;

    /**
     * FROM clause for counting and choosing the page, when from() also joins columns that are only shown (e.g. a
     * lateral "version in use"): filters, `q`, sort keys and the scope must only use its aliases. The page's rows are
     * then picked here and only those rows get the shown-only joins. Null = from().
     */
    public function filterFrom(): ?string
    {
        return null;
    }

    /** Name of the list as the screen titles it, for exported files and notifications. */
    public function title(): string
    {
        return $this->resource();
    }

    /**
     * Columns of an export (D-092): every column of the list with the screen's heading, compound cells split into one
     * typed column per fact. Empty = the list cannot be exported.
     *
     * @return list<ExportColumn>
     */
    public function exportColumns(): array
    {
        return [];
    }

    public function maxPageSize(): int
    {
        return 200;
    }

    /** Plant id expression of a row, for plant-bound resources; null = not plant-bound. */
    public function plantColumn(): ?string
    {
        return null;
    }

    /** Company id expression of a row (for a plant-bound row: its plant's company); null = not company-bound. */
    public function companyColumn(): ?string
    {
        return null;
    }

    /**
     * SQL predicate limiting rows to $scopes: the tenant scope sees everything; a company scope its company (and, for
     * plant-bound rows, that company's plants); a plant scope only its plant — or, for a resource bound to companies
     * only (no plant column), the plant's company. A resource bound to neither plant nor company is visible
     * tenant-wide to anyone holding the view permission.
     *
     * @param  list<Scope>  $scopes
     * @return array{0: string, 1: list<string>}
     */
    final public function scopePredicate(array $scopes): array
    {
        $plant = $this->plantColumn();
        $company = $this->companyColumn();
        if ($plant === null && $company === null) {
            return ['true', []];
        }
        $companies = $plants = [];
        foreach ($scopes as $scope) {
            if ($scope->type === Scope::TENANT) {
                return ['true', []];
            }
            if ($scope->type === Scope::COMPANY || $plant === null) {
                $companies[] = (string) $scope->companyId; // a plant scope reaches its company on company-only resources
            } else {
                $plants[] = (string) $scope->plantId;
            }
        }
        $clauses = $bindings = [];
        if ($company !== null && $companies !== []) {
            $clauses[] = "{$company} = any(?::uuid[])";
            $bindings[] = self::uuidArray($companies);
        }
        if ($plant !== null && $plants !== []) {
            $clauses[] = "{$plant} = any(?::uuid[])";
            $bindings[] = self::uuidArray($plants);
        }

        return $clauses === [] ? ['false', []] : ['('.implode(' or ', $clauses).')', $bindings];
    }

    /**
     * Shapes one database row for the response (decimal and date formatting stay server-side, doc 24 §3.2).
     *
     * @return array<string, mixed>
     */
    public function row(stdClass $row): array
    {
        return (array) $row;
    }

    /**
     * `q` predicate for a code or name of the item a row points to (Field::$searchSql): the item index finds the items,
     * the row's own index on the item id finds the rows — no scan of the whole list behind the join.
     *
     * @param  'code'|'name'  $column
     */
    protected static function itemMatch(string $itemIdColumn, string $column): string
    {
        return "{$itemIdColumn} = any (array(select x.id from items x where x.{$column} {match}))";
    }

    /** @param  list<string>  $ids */
    private static function uuidArray(array $ids): string
    {
        return '{'.implode(',', array_unique($ids)).'}';
    }
}
