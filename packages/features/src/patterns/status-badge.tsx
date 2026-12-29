'use client';

import * as React from 'react';
import { getLocale, StatusBadge, useLocale, type Locale } from '@eora/ui';
import { STATUS_ID } from './status-text.id';

type Tone = 'success' | 'warning' | 'danger' | 'info' | 'neutral';
type Entry = { label: string; tone: Tone };

/**
 * EoraStatusBadge catalogue — one mapping per status domain so every module shows the same label and tone.
 * Stock statuses (DD-01) and document states (doc 16) are separate domains (ADR-0002) and must not be mixed.
 * Adding a status requires a decision-register / doc 16 entry first.
 */
export const STATUS_CATALOGUE = {
  stock: {
    UNRESTRICTED: { label: 'Unrestricted', tone: 'success' },
    PENDING_QC: { label: 'Pending QC', tone: 'info' },
    QC_RELEASED: { label: 'QC released', tone: 'success' },
    HOLD: { label: 'Hold', tone: 'warning' },
    REWORK: { label: 'Rework', tone: 'warning' },
    REJECTED: { label: 'Rejected', tone: 'danger' },
    BLOCKED: { label: 'Blocked', tone: 'danger' },
  },
  document: {
    DRAFT: { label: 'Draft', tone: 'neutral' },
    SUBMITTED: { label: 'Submitted', tone: 'info' },
    // a sales order confirmed into firm demand (doc 16 §12, D-107)
    CONFIRMED: { label: 'Confirmed', tone: 'info' },
    // a request decided against by a second person (D-060, D-100): final, nothing moved
    REJECTED: { label: 'Rejected', tone: 'warning' },
    APPROVED: { label: 'Approved', tone: 'success' },
    RELEASED: { label: 'Released', tone: 'info' },
    // a work order with its first run (D-111); a production run until it is closed
    IN_PROGRESS: { label: 'In production', tone: 'info' },
    // the work order of an accepted output without one, until it is closed (doc 49, D-162)
    PRODUCTION_COMPLETE: { label: 'Production complete', tone: 'success' },
    OPEN: { label: 'Open', tone: 'info' },
    POSTED: { label: 'Posted', tone: 'success' },
    REVERSED: { label: 'Reversed', tone: 'neutral' },
    CANCELLED: { label: 'Cancelled', tone: 'neutral' },
    CLOSED: { label: 'Closed', tone: 'neutral' },
  },
  /**
   * Versioned engineering master — routing versions, BOM revisions (doc 26 §2.4a): edited as Draft, approved by a second
   * person. Conversion data (net weights, conversion profiles, D-080) is validated instead, and retired by hand.
   */
  version: {
    DRAFT: { label: 'Draft', tone: 'neutral' },
    SUBMITTED: { label: 'Submitted', tone: 'info' },
    REJECTED: { label: 'Rejected', tone: 'warning' },
    APPROVED: { label: 'Approved', tone: 'success' },
    SUPERSEDED: { label: 'Superseded', tone: 'neutral' },
    VALIDATED: { label: 'Validated', tone: 'success' },
    RETIRED: { label: 'Retired', tone: 'neutral' },
  },
  /** Rework order (doc 54 W-3): open until its whole quantity is repaired, or the rest is given up. */
  rework: {
    OPEN: { label: 'Open', tone: 'info' },
    COMPLETED: { label: 'Completed', tone: 'success' },
    CANCELLED: { label: 'Cancelled', tone: 'neutral' },
  },
  /** Monthly inventory period per plant (M3-D8, D-102): closing takes no postings, closed is corrected in the open period. */
  period: {
    OPEN: { label: 'Open', tone: 'info' },
    CLOSING: { label: 'Closing', tone: 'warning' },
    CLOSED: { label: 'Closed', tone: 'neutral' },
  },
  /** Delivery Schedule Line (doc 16 §12, D-034). */
  schedule: {
    DRAFT: { label: 'Draft', tone: 'neutral' },
    FIRM: { label: 'Firm', tone: 'info' },
    PARTIALLY_FULFILLED: { label: 'Partially fulfilled', tone: 'warning' },
    FULFILLED: { label: 'Fulfilled', tone: 'success' },
    SUPERSEDED: { label: 'Superseded', tone: 'neutral' },
    CANCELLED: { label: 'Cancelled', tone: 'neutral' },
  },
  /** Master-data record state (doc 29): whether a plant resource takes new use; MAINTENANCE for tooling only. */
  master: {
    ACTIVE: { label: 'Active', tone: 'success' },
    INACTIVE: { label: 'Inactive', tone: 'neutral' },
    MAINTENANCE: { label: 'In maintenance', tone: 'warning' },
  },
  /** Tenant membership (doc 25 §2.6, doc 17): access to the workspace, independent of role assignments. */
  membership: {
    INVITED: { label: 'Invited', tone: 'info' },
    ACTIVE: { label: 'Active', tone: 'success' },
    SUSPENDED: { label: 'Suspended', tone: 'warning' },
    REVOKED: { label: 'Revoked', tone: 'neutral' },
  },
  /** Import job (ADR-0017, D-081): read and checked by the worker, submitted, then committed by someone allowed to. */
  importJob: {
    RESERVED: { label: 'Queued', tone: 'info' },
    VALIDATING: { label: 'Checking', tone: 'info' },
    VALIDATED: { label: 'Checked', tone: 'info' },
    SUBMITTED: { label: 'Submitted', tone: 'info' },
    COMMITTING: { label: 'Committing', tone: 'info' },
    COMMITTED: { label: 'Committed', tone: 'success' },
    REJECTED: { label: 'Rejected', tone: 'neutral' },
    FAILED: { label: 'Failed', tone: 'danger' },
  },
  /** List export (ADR-0018, D-092): queued, written by the worker, downloadable for 24 hours. */
  exportJob: {
    QUEUED: { label: 'Queued', tone: 'info' },
    RUNNING: { label: 'Writing', tone: 'info' },
    DONE: { label: 'Ready', tone: 'success' },
    EXPIRED: { label: 'Deleted', tone: 'neutral' },
    FAILED: { label: 'Failed', tone: 'danger' },
  },
  /** One row of an import file (ADR-0017): SKIPPED = committed by an earlier job of the same file. */
  importRow: {
    VALID: { label: 'Valid', tone: 'success' },
    ERROR: { label: 'Error', tone: 'danger' },
    SKIPPED: { label: 'Already committed', tone: 'neutral' },
    COMMITTED: { label: 'Committed', tone: 'success' },
  },
  /** Variance indicator finality (ADR-0005). Never labelled as loss. */
  indicator: {
    NOT_CALCULABLE: { label: 'Not calculable', tone: 'neutral' },
    PROVISIONAL: { label: 'Provisional', tone: 'warning' },
    FINAL: { label: 'Final', tone: 'success' },
  },
} as const satisfies Record<string, Record<string, Entry>>;

export type StatusDomain = keyof typeof STATUS_CATALOGUE;
export type StatusOf<D extends StatusDomain> = keyof (typeof STATUS_CATALOGUE)[D];

/**
 * Label and tone of a status in the language in use. For columns, options and messages made outside a render; a badge on
 * screen is `DomainStatusBadge`, which follows a change of language by itself.
 */
export function statusEntry<D extends StatusDomain>(domain: D, status: StatusOf<D>, locale: Locale = getLocale()): Entry {
  const entry = (STATUS_CATALOGUE[domain] as Record<string, Entry>)[status as string];
  if (!entry) return { label: String(status), tone: 'neutral' };
  return locale === 'id' ? { ...entry, label: (STATUS_ID[domain] as Record<string, string>)[status as string] ?? entry.label } : entry;
}

/** Text is always rendered; colour is supplementary (WCAG 1.4.1). */
export function DomainStatusBadge<D extends StatusDomain>({ domain, status, className }: { domain: D; status: StatusOf<D>; className?: string }) {
  const e = statusEntry(domain, status, useLocale());
  return (
    <StatusBadge tone={e.tone} className={className} data-status={String(status)}>
      {e.label}
    </StatusBadge>
  );
}
