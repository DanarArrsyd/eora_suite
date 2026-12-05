/** Master Data module items on the live API (M2 steps 1c–6d, D-074, D-076); Demand → Customers / Customer Part Mapping open the same screens. */
export const MASTER_IMPLEMENTED = [
  'plants',
  'work-centers',
  'calendars',
  'reconciliation-settings',
  'items',
  'units',
  'customers',
  'customer-parts',
  'suppliers',
  'process-types',
  'routings',
  'boms',
  'conversion-data',
  'planning-parameters',
  'import',
  'exports',
] as const;
export const DEMAND_MASTER_IMPLEMENTED = ['customers', 'customer-parts'] as const;
