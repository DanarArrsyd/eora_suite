<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner-aware MRP and release (A2, doc 39 slice 4, D-141 D-3/D-4, D-156).
 * - `supplier_inbound_lines.owner_customer_id`: who will own the expected material (NULL = company, D-4). A receipt
 *   against the line takes the same owner.
 * - `mrp_orders.customer_id`: for a MAKE order the production customer its work order gets on release (NULL = company);
 *   for a BUY line the customer who must supply the material ("customer to supply"; NULL = company to buy).
 * - `mrp_requirements.customer_id`: the customer the parent order is made for (NULL = company).
 * - `mrp_supplies.owner_customer_id`: the owner of the supply (inbound owner, the work order's customer; NULL = company).
 * All NULL in runs calculated before this change: their history stays as it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE supplier_inbound_lines ADD COLUMN owner_customer_id uuid,
              ADD CONSTRAINT supplier_inbound_lines_owner_customer_fk FOREIGN KEY (tenant_id, owner_customer_id) REFERENCES customers (tenant_id, id);
            ALTER TABLE mrp_orders ADD COLUMN customer_id uuid,
              ADD CONSTRAINT mrp_orders_customer_fk FOREIGN KEY (tenant_id, customer_id) REFERENCES customers (tenant_id, id);
            ALTER TABLE mrp_requirements ADD COLUMN customer_id uuid,
              ADD CONSTRAINT mrp_requirements_customer_fk FOREIGN KEY (tenant_id, customer_id) REFERENCES customers (tenant_id, id);
            ALTER TABLE mrp_supplies ADD COLUMN owner_customer_id uuid,
              ADD CONSTRAINT mrp_supplies_owner_customer_fk FOREIGN KEY (tenant_id, owner_customer_id) REFERENCES customers (tenant_id, id);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE mrp_supplies DROP CONSTRAINT IF EXISTS mrp_supplies_owner_customer_fk, DROP COLUMN IF EXISTS owner_customer_id;
            ALTER TABLE mrp_requirements DROP CONSTRAINT IF EXISTS mrp_requirements_customer_fk, DROP COLUMN IF EXISTS customer_id;
            ALTER TABLE mrp_orders DROP CONSTRAINT IF EXISTS mrp_orders_customer_fk, DROP COLUMN IF EXISTS customer_id;
            ALTER TABLE supplier_inbound_lines DROP CONSTRAINT IF EXISTS supplier_inbound_lines_owner_customer_fk, DROP COLUMN IF EXISTS owner_customer_id;
            SQL);
    }
};
