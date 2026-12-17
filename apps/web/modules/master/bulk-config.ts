import type { BulkConfig } from './types';

/**
 * Bulk actions of a versioned record checked by a second person (A18, D-166): submit drafts, approve or reject submitted
 * ones with one reason, and — for the Supervisor in single-operator mode — submit and approve in one step (D-167).
 */
export function versionBulk(noun: string, permission: { submit: string; approve: string }, verb: 'approve' | 'validate' = 'approve'): BulkConfig {
  const Verb = verb === 'approve' ? 'Approve' : 'Validate';
  return {
    noun,
    actions: [
      { action: 'submit', label: 'Submit for approval', statuses: ['DRAFT'], permission: permission.submit },
      { action: 'submit_approve', label: `Submit and ${verb}`, statuses: ['DRAFT'], permission: permission.approve, selfApproval: true },
      { action: 'approve', label: Verb, statuses: ['SUBMITTED'], permission: permission.approve },
      { action: 'reject', label: 'Reject', statuses: ['SUBMITTED'], permission: permission.approve, reason: true, danger: true },
    ],
  };
}
