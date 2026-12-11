<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner-aware MPS (A1, doc 39 slice 3, D-141, D-156). A calculation keeps who a demand is for and who owns a supply:
 * `mps_demands.customer_id` (the sales order's / forecast's customer) and `mps_supplies.owner_customer_id` (the lot owner,
 * or the WO's customer; NULL = company). Both are NULL in MPS calculated before this change (their history stays as it
 * was). `mps_item_owners` keeps, per item and owner (NULL = company), what the netting did: opening, receipts, demand,
 * covered from its own stock, from company stock (for the company row: given to customers), short and closing. It is
 * written only for items with customer-owned supply (D-6 a) and follows the other calculation rows: written while the
 * version is a draft, by a planner of its plant (eora_guard_mps_rows), deleted on recalculation.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE mps_demands ADD COLUMN customer_id uuid,
              ADD CONSTRAINT mps_demands_customer_fk FOREIGN KEY (tenant_id, customer_id) REFERENCES customers (tenant_id, id);
            ALTER TABLE mps_supplies ADD COLUMN owner_customer_id uuid,
              ADD CONSTRAINT mps_supplies_owner_customer_fk FOREIGN KEY (tenant_id, owner_customer_id) REFERENCES customers (tenant_id, id);

            CREATE TABLE mps_item_owners (
              tenant_id uuid NOT NULL REFERENCES tenants (id),
              id uuid NOT NULL DEFAULT uuidv7(),
              mps_version_id uuid NOT NULL,
              mps_item_id uuid NOT NULL,
              owner_customer_id uuid,
              opening numeric(20, 6) NOT NULL,
              receipts numeric(20, 6) NOT NULL CHECK (receipts >= 0),
              demand numeric(20, 6) NOT NULL CHECK (demand >= 0),
              from_own numeric(20, 6) NOT NULL CHECK (from_own >= 0),
              from_company numeric(20, 6) NOT NULL CHECK (from_company >= 0),
              shortfall numeric(20, 6) NOT NULL CHECK (shortfall >= 0),
              closing numeric(20, 6) NOT NULL,
              created_at timestamptz NOT NULL,
              created_by uuid NOT NULL,
              updated_at timestamptz NOT NULL,
              updated_by uuid NOT NULL,
              version integer NOT NULL,
              PRIMARY KEY (id),
              UNIQUE (tenant_id, id),
              UNIQUE NULLS NOT DISTINCT (tenant_id, mps_item_id, owner_customer_id),
              FOREIGN KEY (tenant_id, mps_item_id, mps_version_id) REFERENCES mps_items (tenant_id, id, mps_version_id),
              FOREIGN KEY (tenant_id, owner_customer_id) REFERENCES customers (tenant_id, id)
            );
            CREATE INDEX mps_item_owners_version_idx ON mps_item_owners (tenant_id, mps_version_id);
            CREATE TRIGGER stamp_audit BEFORE INSERT OR UPDATE ON mps_item_owners FOR EACH ROW EXECUTE FUNCTION eora_stamp_audit();
            CREATE TRIGGER guard_mps_rows BEFORE INSERT OR UPDATE OR DELETE ON mps_item_owners FOR EACH ROW EXECUTE FUNCTION eora_guard_mps_rows();
            ALTER TABLE mps_item_owners ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_isolation ON mps_item_owners TO eora_app
              USING (tenant_id = (SELECT c.tenant FROM ctx_api.context() c)) WITH CHECK (tenant_id = (SELECT c.tenant FROM ctx_api.context() c));
            GRANT SELECT, INSERT, DELETE ON mps_item_owners TO eora_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS mps_item_owners;
            ALTER TABLE mps_supplies DROP CONSTRAINT IF EXISTS mps_supplies_owner_customer_fk, DROP COLUMN IF EXISTS owner_customer_id;
            ALTER TABLE mps_demands DROP CONSTRAINT IF EXISTS mps_demands_customer_fk, DROP COLUMN IF EXISTS customer_id;
            SQL);
    }
};
