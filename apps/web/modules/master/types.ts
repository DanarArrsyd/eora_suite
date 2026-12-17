import type * as React from 'react';
import type { EoraColumn, FilterField } from '@eora/features/patterns';
import type { Option, SortRule } from '@eora/features/data';

/* Master Data screens (doc 29 §1, D-072): one config per query resource; the screen is shared. */

/** Every row of a master query resource carries these (doc 24 §5.2). */
export type MasterRow = { id: string; code: string; version: number; status?: string };

/** Picker lists loaded from other query resources. */
export type OptionSource =
  | 'companies'
  | 'plants'
  | 'warehouses'
  | 'workCenters'
  | 'uoms'
  | 'items'
  | 'madeItems'
  | 'finishedItems'
  | 'firmDeliveries'
  | 'materials'
  | 'customers'
  | 'dies'
  | 'suppliers'
  | 'receivedItems'
  | 'rmLocations'
  | 'locations'
  | 'stockLines'
  | 'physicalLocations'
  | 'lots'
  | 'materialAtProduction'
  | 'workOrders'
  | 'inboundLines';

export type FieldSpec = {
  key: string;
  label: string;
  kind: 'text' | 'select' | 'number' | 'date';
  required?: boolean;
  hint?: string;
  /** Static options, or a live picker. */
  options?: Option[] | OptionSource;
  /** Live pickers of long lists: typeahead looked up on the server (a page at a time) instead of loading every row. */
  search?: boolean;
  /** Live pickers: filters from the record the drawer acts on (e.g. locations of the row's plant and kind). */
  optionFilter?: (row: unknown) => Record<string, string | string[]>;
  /** Live pickers: fixed choices listed before the loaded ones (e.g. "Company" as material owner). */
  leadOptions?: Option[];
  /** Shown only when creating (codes and parents are fixed afterwards). */
  createOnly?: boolean;
  /** Shown only when editing (e.g. status: a new record always starts active). */
  editOnly?: boolean;
  /** Takes the whole row of the form page's two-column grid (long choices, notes). */
  wide?: boolean;
  /** Codes: upper-cased while typing. */
  code?: boolean;
  /** Allowed code characters (default A-Z, 0-9, "_", "-"). */
  codePattern?: { pattern: RegExp; message: string };
  /** Date fields: no day before today (tenant calendar). */
  notBeforeToday?: boolean;
  /** Date fields: no day before this one (e.g. today at the record's plant); wins over `notBeforeToday`. */
  minDate?: string;
  maxLength?: number;
  /** For number fields: allowed decimals (0 = whole numbers). */
  decimals?: number;
  min?: number;
  max?: number;
  /** For number fields: above zero (a quantity to post). */
  positive?: boolean;
};

export type FormValues = Record<string, string>;

/** The form's idempotency key: stable until a submission succeeds, so a retried posting replays (ADR-0014). */
export type SubmitContext = { idempotencyKey: string };

/** A posting asks before it is sent: posted documents are never edited, only reversed (doc 32 §1). */
export type Confirmation = { title: string; description: string; confirmLabel: string };

/** The bulk actions of the API (A18, D-166 M-2; `submit_approve` / `submit_release`: the Supervisor's one step, D-167). */
export type BulkActionName = 'submit' | 'approve' | 'reject' | 'withdraw' | 'submit_approve' | 'release' | 'return' | 'cancel' | 'submit_release';

export type BulkActionConfig = {
  action: BulkActionName;
  /** Button text, e.g. "Submit for approval". */
  label: string;
  /** The rows it applies to, by the status of the record it acts on; the others are left out before sending. */
  statuses: readonly string[];
  /** Shown only to holders of this permission; the server decides each row. */
  permission: string;
  /** One reason for every row (Return, Reject, Cancel). */
  reason?: boolean;
  /** Only while the Supervisor may approve their own work (single-operator mode). */
  selfApproval?: boolean;
  danger?: boolean;
};

export type BulkConfig = {
  /** The bulk target (default: the list's resource). */
  resource?: string;
  /** What a selected row is called in the counts, e.g. "BOM versions". */
  noun: string;
  actions: readonly BulkActionConfig[];
};

export type MasterResource<T extends MasterRow> = {
  /** Section id (`?show=<id>`). */
  id: string;
  resource: string;
  /** View / change permission hints (default: organisation master). The server decides. */
  permission?: {
    view: string;
    create: string;
    label: string;
    /** Other permissions that also read the list (e.g. an approver's). */ alsoView?: readonly string[];
  };
  /** No create action on this screen (records come from elsewhere). */
  noCreate?: boolean;
  /** Records are added but never edited (e.g. versions); the drawer only shows them. */
  appendOnly?: string;
  title: string;
  /** The create button when it is not "New <singular>" (e.g. "New close request" on a list of periods). */
  createLabel?: string;
  /** The create button opens this page instead of the built-in form page (a record with several lines, e.g. a material issue). */
  createHref?: string;
  /** One more page to start from, beside the create button (e.g. Generate SPK); shown to holders of every permission listed. */
  secondaryAction?: { label: string; href: string; permissions: string[] };
  /** The drawer's submit button when it is not "Create <singular>" (e.g. "Add line" on an order's page). */
  submitLabel?: string;
  /** Plural and singular nouns for counts, empty states and buttons. */
  itemLabel: string;
  singular: string;
  columns: EoraColumn<T>[];
  filters: FilterField[];
  /** Filters whose options load from a list the user may lack (filter key → that list's view permission): hidden without it. */
  filterPermissions?: Record<string, string>;
  defaultSort: SortRule[];
  searchPlaceholder: string;
  rowLabel: (row: T) => string;
  /** Form fields; `createOnly` ones are read-only on edit. */
  fields: FieldSpec[];
  /** Initial form values for a new record. */
  blank: FormValues;
  /** Form values of an existing record. */
  toForm: (row: T) => FormValues;
  create: (values: FormValues, ctx: SubmitContext) => Promise<unknown>;
  /** Saves the edit at the row's version (If-Match); omitted keys are unchanged. */
  update: (row: T, values: FormValues, ctx: SubmitContext) => Promise<unknown>;
  /**
   * Rows act through their own permission and label instead of an edit (e.g. Release on BLOCKED stock): the drawer
   * submits `update` with the action's label and shows `drawerTitle`.
   */
  rowAction?: {
    label: string;
    permission: string;
    deniedReason: string;
    /** Lists the drawer reads (e.g. locations for a destination): without them the action cannot be completed. */
    needs?: { permission: string; reason: string }[];
  };
  drawerTitle?: (row: T) => string;
  /** Filters every list and export of this screen applies (e.g. only BLOCKED stock). */
  fixedFilters?: Record<string, string | string[]>;
  /** Columns hidden until the user shows them in Column settings (keeps the table inside the page at 1440 px). */
  defaultHidden?: string[];
  /** Screen filters as the query API reads them (e.g. one Owner choice → `ownership` or `ownerCustomerId`); list and export alike. */
  mapFilters?: (filters: Record<string, string | string[]>) => Record<string, string | string[]>;
  /** The notice after a create or row action, from the server's answer. */
  savedMessage?: (result: unknown) => string;
  /** The line under that notice (default: the list shows the posted stock). */
  savedNote?: string;
  /**
   * Checks that need data of the chosen records (e.g. the item's unit decimals) before anything is asked or sent:
   * field key → message; empty when the values are fine.
   */
  check?: (values: FormValues, row: T | null) => Promise<Record<string, string>>;
  /** Ask before the create or row action is sent. */
  confirm?: (values: FormValues, row: T | null) => Confirmation;
  /** Extra read-only facts shown at the top of the edit drawer. */
  facts?: (row: T) => { label: string; value: React.ReactNode }[];
  /**
   * The record has its own page (e.g. a routing with versions and operations): rows open it instead of the edit drawer,
   * and a newly created record opens it. Receives the row, or the created record from the create response.
   */
  openHref?: (row: T) => string;
  /** A reason the record cannot be edited (e.g. virtual locations). */
  readOnly?: (row: T) => string | undefined;
  /** A18 (D-166): rows can be selected and acted on together (the server runs each row as the single action). */
  bulk?: BulkConfig;
};

/**
 * A save whose first write committed and a later one failed (e.g. the item was saved, its specification was not).
 * The screen refreshes, closes the drawer and says exactly which part was saved; nothing is reported as unsaved.
 */
export class PartialSave extends Error {
  constructor(message: string) {
    super(message);
    this.name = 'PartialSave';
  }
}
