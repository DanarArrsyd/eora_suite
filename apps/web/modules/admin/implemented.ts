/** Administration items running on the live API: access (M1, doc 28 §1) and the company (M2 step 1; the rest of the organisation master is in Master Data, D-076). */
export const ADMIN_IMPLEMENTED = ['users', 'roles', 'company', 'single-operator-mode', 'self-approvals'] as const;
