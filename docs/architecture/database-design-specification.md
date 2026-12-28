# Database Design Specification
## Charity Management SaaS Platform

**Version:** 1.0 — reconstructed project baseline  
**Database:** PostgreSQL | **Architecture:** Modular monolith, shared-database multi-tenancy

## 1. Purpose and scope

This document defines the database baseline for a SaaS platform serving independent charities. The platform replaces fragmented spreadsheets and manual processes with controlled beneficiary records, social assessments, assistance workflows, donor/donation records, basic cash management, documents, and audit history.

### Confirmed decisions

| Area | Decision |
|---|---|
| Organization structure | Independent organizations; each charity is a tenant |
| Tenancy | Shared PostgreSQL database and schema |
| Application architecture | Modular monolith |
| Branches | Supported; branch-level access is separate from tenant isolation |
| Beneficiary model | Families and independent individuals |
| Approvals | Configurable by organization and assistance type |
| Accounting | Basic operational cash management, not double-entry accounting |
| Financial accounts | Bank accounts and cashboxes; e-wallets can be supported |

### MVP modules
- Tenants, branches, tenant settings.
- Users, roles, permissions, branch access.
- Families, beneficiaries, family memberships.
- Social assessments, criteria, classifications, eligibility history.
- Assistance types, requests, configurable approvals, distributions.
- Donors, donations, allocations, receipts.
- Financial accounts, operational transactions, expenses.
- Private documents, document links, audit logs.
- Controlled Excel import/export.

Out of MVP: full accounting, HR/payroll, inventory, procurement, online donation gateway, donor/beneficiary portals, advanced BI.

## 2. Design conventions

- Plural `snake_case` table names; `snake_case` columns.
- UUID primary keys.
- Tenant-owned tables include `tenant_id`.
- Add nullable `branch_id` only where organization-wide records are allowed.
- Use `timestamptz` for timestamps and UTC storage.
- Use `numeric(14,2)` for money, never floating point.
- Add `created_at`, `updated_at`; use `deleted_at` selectively.
- Use tenant-aware composite foreign keys: parent `UNIQUE (tenant_id, id)`, child FK `(tenant_id, parent_id)`.
- Use database constraints for stable invariants; business services for multi-row rules.

## 3. Platform and organization

### `tenants`
`id uuid PK`, `name`, `slug UNIQUE`, `legal_name`, `status`, `timezone`, `locale`, timestamps. A tenant is one independent charity.

### `branches`
`id`, `tenant_id FK`, `code`, `name`, `address`, `phone`, `is_active`, timestamps. Constraints: `UNIQUE (tenant_id,id)` and `UNIQUE (tenant_id,code)`.

### `tenant_settings`
`id`, `tenant_id FK`, `setting_key`, `setting_value jsonb`, timestamps. One row per setting: `UNIQUE (tenant_id,setting_key)`. *(Changed 2026-12-22 from one JSONB row per tenant.)* Do not store plaintext secrets in settings.

### `plans` and `subscriptions`
Platform-level billing tables. `plans` contains code, name, limits/features JSONB and active status. `subscriptions` links tenant and plan with status and effective dates.

## 4. Identity and access management

Tables:
- `users`: tenant-scoped login identity; name, email (unique per tenant, stored in lowercase), optional home branch, active status, `organization_wide_access` flag, last login.
- `roles`: tenant-defined roles; code unique per tenant. System roles are protected by PostgreSQL policies.
- `permissions`: platform-defined permission catalogue.
- `role_permissions`: role-to-permission mapping.
- `user_roles`: user-to-role mapping.
- `user_branch_access`: branch grants. No grants means no branch access; reaching every branch needs the explicit `organization_wide_access` flag.
- `user_passwords`: the password hash of each user, one row each. The application role has no access and sets one only through `set_password()`.
- `user_sign_ins`: person, SHA-256 of a random secret (unique), start, end after 12 hours at most, and when it was ended. The application role has no access; `current_actor()` tells who is signed in.
- `access_changes`: append-only record of changes of access, with the person who was signed in and the role of the database. The application role has no access.

Implemented in Milestone 2: see `docs/iam-architecture.md` and `docs/authorization-model.md`.

For MVP, a user belongs to one tenant. Authorization requires authentication, trusted tenant resolution, tenant membership, permission check, and branch-scope check. UI hiding is not authorization.

## 5. Families and beneficiaries

### `families`
`id`, `tenant_id`, `branch_id`, `family_code`, `name`, `address`, `city`, `district`, `notes`, `status` (`active`, `inactive`, `archived`), timestamps. Unique `(tenant_id,family_code)`.

`branch_id` is required, because a record without a branch is visible only to users with organization-wide access. Household size is not stored; it is the number of active members. Also unique on `(tenant_id,branch_id,id)`, the target of the branch rule below.

### `beneficiaries`
`id`, `tenant_id`, `branch_id`, `beneficiary_code`, `full_name`, status, timestamps, and optional national ID, gender, date of birth, marital status, occupation, employment status, monthly income, education level, health notes, address, city, district and notes. Unique `(tenant_id,beneficiary_code)` and, when supplied, `(tenant_id,national_id)`. Also unique on `(tenant_id,branch_id,id)`, the target of the branch rule below. Phone numbers are held only in `beneficiary_contacts`. National ID, monthly income and health notes need `beneficiaries.view_sensitive`. Collect only necessary personal data; mask sensitive identifiers and restrict access.

### `family_members`
`id`, `tenant_id`, `family_id`, `beneficiary_id`, `branch_id`, generated `active_branch_id`, optional `relationship` to the head, `is_head`, `started_at`, nullable `ended_at`, `notes`, timestamps. A membership is active while `ended_at` is null. (The dates were first named `valid_from` and `valid_to`; renamed in the approved Milestone 3 scope.)

**Membership rule** (approved 2026-12-22, implemented in Milestone 3):

1. A beneficiary has at most one active family membership at any time.
2. A beneficiary can move to another family once the previous membership has ended.
3. Past memberships are kept, with their start and end dates, and never deleted.
4. A beneficiary may belong to no family, as an independent beneficiary.
5. The rule applies within a tenant, and tenant isolation is preserved.

PostgreSQL enforces rule 1 with the partial unique index `uq_active_family_membership` on `(tenant_id, beneficiary_id) WHERE ended_at IS NULL`, and rule 3 by giving the application role no `DELETE` privilege and no way to change an ended membership. `uq_active_family_head` allows one active head per family. That the dates of past memberships do not overlap is checked by the application only.

**Branch rule** (approved 2026-12-22): `ACTIVE_FAMILY_MEMBERS_AND_FAMILY_MUST_SHARE_THE_SAME_BRANCH = TRUE`. This names a fixed rule, not a setting.

1. Every family belongs to exactly one branch.
2. A beneficiary with an active family membership belongs to the family's branch.
3. An independent beneficiary may belong to any branch.
4. A beneficiary cannot change branch while an active member of a family that stays.
5. A family moves to another branch together with all its active members, or not at all.
6. Ended memberships do not change and keep the branch they had.

PostgreSQL enforces rules 2, 4 and 5 with two composite foreign keys from `family_members`: `(tenant_id, active_branch_id, family_id)` to `families` and `(tenant_id, active_branch_id, beneficiary_id)` to `beneficiaries`. `active_branch_id` is generated: it equals `branch_id` while the membership is active and is null afterwards. Referencing `branch_id` directly would bind ended memberships too, so a family with any history could never move without rewriting it, against rule 6. The keys are deferrable so that one transaction can move everyone. `branch_id` is required on all three tables, so there are no organization-wide records to allow for.

See [families-and-beneficiaries.md](../families-and-beneficiaries.md) and [family-membership-rules.md](../family-membership-rules.md).

### `beneficiary_contacts`
`id`, `tenant_id`, `beneficiary_id`, `contact_type` (`mobile`, `phone`, `email`, `other`), `contact_value`, `is_primary`, `notes`, timestamps. Values may repeat, because households share phones. At most one contact per beneficiary is primary.

## 6. Social assessment and eligibility

This module and assistance (section 7) must respect the branch rule in section 5; see the acceptance criteria in the implementation blueprint.

Implemented in Milestone 4 (design approved 2026-12-22). Rules and routes are in [social-assessments.md](../social-assessments.md). All tables have `id`, `tenant_id` and a creation timestamp.

- `assessment_criteria`: `code`, `applies_to` (`family`, `individual`, `both`), `is_active`. Unique `(tenant_id,code)`.
- `assessment_criterion_versions`: `version`, `name`, `data_type` (`text`, `number`, `boolean`, `select`), `options` jsonb, `is_required`, `weight`, `points_if_yes`, `points_if_no`. Never updated. Unique `(tenant_id,assessment_criterion_id,version)`.
- `social_assessments`: subject, `branch_id`, `researcher_user_id`, `assessment_date`, `status` (`draft`, `completed`, `cancelled`), `observations`, `results`, `notes`, `total_score`, `corrects_assessment_id`, `completed_at`, `completed_by_user_id`.
- `assessment_values`: one row per criterion in an assessment, with the exact version, a column for each answer type, and the points earned. Unique `(tenant_id,social_assessment_id,assessment_criterion_id)`.
- `beneficiary_classifications`: `code`, `category`, `name`, `description`, `is_active`. Unique `(tenant_id,code)`.
- `beneficiary_classification_assignments`: subject, `branch_id`, classification, `category`, `classification_name` as it was, `reason`, `effective_from`, nullable `effective_to`, who assigned and ended it, `end_reason`.
- `eligibility_history`: subject, `branch_id`, `assistance_type_id`, `assistance_type_name` as it was, `decision_number`, `status` (`eligible`, `ineligible`, `suspended`), `effective_from`, `expires_at`, `decided_on`, `rationale`, `social_assessment_id`, `decided_by_user_id`. Never updated.

**XOR rule:** social assessments, classification assignments and eligibility records reference exactly one subject: `CHECK (num_nonnulls(family_id, beneficiary_id) = 1)`. A beneficiary may be a subject whether or not they belong to a family.

**Branch:** a trigger copies `branch_id` from the subject, so it cannot be wrong. It records where the work was done. Access follows the subject's present branch.

**Changes from the first design:** criteria have versions, so that completed assessments keep what was asked; completion replaces submission and approval; `status` replaces the ERD's `is_eligible`, to allow suspension; and eligibility is decided per type of support.

## 7. Assistance

Implemented in Milestone 5 (design approved 2026-12-22). Rules and routes are in [assistance.md](../assistance.md). All tables have `tenant_id`, and `branch_id` where noted is set by a trigger from the subject.

### `assistance_types`
Tenant-configurable: `code`, `name`, `description`, `applies_to` (`family`, `individual`, `both`), `is_active`, `requires_eligibility`, `requires_assessment`. Added in Milestone 4, because eligibility refers to it.

### `assistance_requests`
Subject, `branch_id`, `assistance_type_id`, `assistance_type_name` as it was, `request_number` (per tenant, given at submission), `priority`, `status`, `created_by_user_id`.

- `assistance_request_revisions`: what was asked at each submission: `revision_number`, `reason`, `notes`, `eligibility_decision_id`, `submitted_at`, `submitted_by_user_id`. Fixed once submitted. Repeats the subject and type so that foreign keys can prove that the eligibility decision fits.
- `assistance_request_items`: `line_number`, `kind` (`money`, `in_kind`), `description`, `quantity numeric(14,2)`, `unit` (the currency code for money), `estimated_unit_value`.
- `assistance_request_closures`: `reason`, `closed_by_user_id` and time of each closing. Never changed.
- `assistance_request_editors`: who edited the request after it was started, once each. Never changed.
- `assistance_approved_items`: `requested_quantity`, `approved_quantity` and `allocated_quantity` of each item of the approved revision.

### `assistance_allocations`
Part of an approved item set aside: `branch_id`, `quantity`, `delivered_quantity`, `released_quantity`, `planned_on`, `funding_note`, `client_reference`, `allocated_by_user_id`. `assistance_allocation_releases` holds the quantity, reason and person of each release, and is never changed.

### `assistance_distributions`
One handover, of money or in kind (`kind`): `branch_id`, `distributed_on`, `delivery_method`, `payment_reference`, recipient (a beneficiary, or a name and relationship), `acknowledgement`, `notes`, `client_reference`, recorder, and reversal details. For money, triggers also keep `closings_before` and `reversed_on`, so that reports of closed days do not change. `assistance_distribution_items` holds the quantity taken from each allocation.

**Quantity rule:** delivered ≤ allocated ≤ approved ≤ requested, for every item. Triggers keep the totals, which the runtime role cannot write, and check constraints refuse any excess.

**Changes from the first design:** amounts moved to items, so that one request can hold money and goods; revisions keep what was asked before a return; allocation is separate from distribution; and a distribution is reversed instead of having a status.

## 8. Configurable approvals

- `approval_workflows`: logical tenant workflow, for one assistance type or, without one, the default. One active workflow for each.
- `approval_workflow_versions`: `version`, `published_at`, `published_by_user_id`. A draft until published, then immutable.
- `approval_workflow_steps`: `step_order`, `name` and `role_id`, belonging to a version.
- `approval_requests`: one round of approval, for one revision and one exact version: `current_step_id`, `status`, `submitted_by_user_id`, `finished_at`.
- `approval_actions`: step, actor, `action` (`approve`, `reject`, `return`), comment, timestamp. Never changed. The actor cannot have started, edited or submitted the request, or act twice in a round.
- `approval_action_items`: quantities an approver lowered.

Editing a workflow creates a new published version; running requests remain bound to their original version. MVP approval scope is assistance requests; expense approval is not included.

## 9. Donors and donations

- `donors`: tenant donor code, donor type (individual/organization/anonymous), optional name/contact details, active status.
- `donations`: tenant/branch, optional donor, donation number/date/type, payment method, amount/currency, restriction details, status. Types include cash, zakat, sadaqah, sponsorship, restricted, and in-kind.
- In-kind donations include item description and quantity; estimated value is optional and distinct from cash received.
- `donation_allocations`: donation-to-purpose/fund allocations; allocation totals must not exceed received value.
- `donation_receipts`: receipt number, donation, issue date, issuer, delivery method, status.

Receipt cardinality (one receipt versus multiple reissues) remains an explicit business decision.

## 10. Basic operational finance

Built in parts; see [finance.md](../finance.md).

### `financial_accounts`
Tenant, nullable branch, code, name, type (`cashbox`, `bank`, `e_wallet`), the organization's currency, bank name and account number, whether it may be overdrawn, active status. No balance is stored; an opening balance is a transaction.

### `financial_account_assignments` and `financial_account_events`
Who may use an account, now and before, with at most one custodian; and what happened to the account itself.

### `financial_categories`
Tenant-defined, for income or for expenses.

### `financial_transactions`
One row per transaction: type (`income`, `expense`, `transfer`, `opening_balance`), status (`draft`, `posted`, `cancelled`), number, date, positive amount, currency, source and/or destination account, category, branch, method, payer or payee, description, reference, recorder and poster. A reversal also has the original it reverses, a kind (`correction`, `refund`) and a reason. A transfer has both accounts in the same row, so one side cannot exist without the other. The view `financial_movements` lists what each posted transaction did to each account.

### `financial_closings`
The last closed day, reason, person and time. Every closing or reopening adds a row, numbered per tenant, and the latest counts. Nothing is posted on or before the last closed day.

### `financial_setups`
One row per organization that uses finance: the start, the categories for assistance and for returned money, person and time. From the start, every delivery of money has exactly one payment, except vouchers handed out before they had accounts (`before_voucher_accounts`). It is linked by `assistance_distribution_id` and checked at the end of the transaction. Earlier deliveries have none; a wrong one is replaced through `replaces_distribution_id`, and income from a refund that did not happen is corrected at the same time.

These are operational account movements, **not double-entry journal lines**. Posted transactions are immutable; corrections use reversals. There are no separate tables for lines or expenses. Uploaded evidence will be managed through `documents`.

## 11. Documents and audit

- `documents`: tenant, storage, name of the encryption key, original filename, MIME type, size, SHA-256, uploader, sensitive or not, time. Never changed or deleted by the application.
- `document_scans`: results of virus scans, written only by the role `charity_scanner`. The view `document_states` shows what they say together.
- `financial_transaction_documents`: the one transaction that a document belongs to; at most ten each. Other entities get link tables of their own.
- `document_events`: who did what with a document: uploads, downloads, refused downloads, and whether it is sensitive, which the view `document_sensitivity` shows.
- Decided, not built yet: decisions on evidence, rules and checks when posting ([design](financial-documents-design.md)).
- `audit_logs`: tenant, actor, action, subject type/id, redacted old/new JSON, IP/user-agent, occurrence time.

Store file bytes encrypted in private storage: at first a folder on the server, later object storage. Check authorization at every download; no address works without signing in. Never log passwords, tokens, full national IDs, or document contents.

## 12. Tenant isolation and RLS

Enable RLS on every tenant-owned table and consider `FORCE ROW LEVEL SECURITY`. Runtime DB role must not be superuser, table owner where avoidable, or `BYPASSRLS`. Use a separate migration/owner role.

Set tenant context transaction-locally, e.g.:

```sql
SELECT set_config('app.current_tenant_id', :tenant_id, true);
```

The third argument makes it transaction-local. All tenant queries must execute within the transaction carrying that context. Do not use session-level tenant variables with pooled connections. Missing context must fail closed.

Example:

```sql
ALTER TABLE branches ENABLE ROW LEVEL SECURITY;
ALTER TABLE branches FORCE ROW LEVEL SECURITY;

CREATE POLICY branches_tenant_isolation ON branches
USING (tenant_id = current_setting('app.current_tenant_id', true)::uuid)
WITH CHECK (tenant_id = current_setting('app.current_tenant_id', true)::uuid);
```

Tenant resolution must use trusted hostname/domain mapping or authenticated membership; do not trust arbitrary request `tenant_id` values or expose unrestricted tenant enumeration. RLS does not replace branch authorization.

## 13. Indexing

Index tenant IDs, foreign keys, tenant-specific codes, common `(tenant_id,status)` and `(tenant_id,branch_id,status)` filters, and common date filters. Add JSONB GIN indexes only for demonstrated query patterns.

## 14. Excel migration

Use a staged import: upload, column mapping, normalization, validation, duplicate detection, preview, conflict resolution, chunked import, and summary report. Never import credentials, hidden helper/formula columns, or unrelated personal data. Do not log national IDs or phone numbers in row errors. Do not auto-merge ambiguous people by name similarity alone.

## 15. Future accounting extension

When approved, add separate `chart_of_accounts`, `accounting_periods`, `journal_entries`, `journal_entry_lines`, `cost_centers`, `fund_accounts`, and `bank_reconciliations`. Do not reinterpret operational transaction lines as journal lines.

## 16. Acceptance criteria

- Cross-tenant reads/writes are blocked by application controls and RLS under runtime role.
- Branch-restricted users cannot access unauthorized branches.
- Family and individual beneficiary workflows both work.
- Subject XOR constraints are enforced.
- Workflow instances preserve immutable versions.
- Transfers balance by currency and post atomically.
- Posted financial transactions cannot be silently edited.
- Private documents require authorization.
- Sensitive values are redacted from logs.
- Imports expose conflicts and row-level outcomes.

## 17. Open decisions

Donation receipt cardinality; in-kind catalogue and stock (requests use a free description and unit); branch visibility for donors; multi-currency rules; sensitive-data retention.

Decided 2026-12-22: tenants are looked up by subdomain, matched to `tenants.slug`. Custom domains remain open.
