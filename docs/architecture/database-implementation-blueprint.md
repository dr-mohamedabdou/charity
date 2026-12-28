# Database Implementation Blueprint
## Charity Management SaaS Platform

**Version:** 1.0 — reconstructed project baseline  
**Target:** Laravel / PHP / PostgreSQL  
**Architecture:** Modular monolith, shared database multi-tenancy

## 1. Purpose

This blueprint turns the database design and ERD into an incremental implementation plan. Implement one milestone at a time, test it, review it, and only then proceed. Do not generate the entire platform in one pass.

## 2. Recommended stack

- PHP 8.3+
- Laravel 13 (verify current stable release and package compatibility before project setup)
- PostgreSQL
- Vue 3 + TypeScript + Inertia.js
- Redis for queues/cache where justified
- Linux + Nginx
- Private storage for documents: at first an encrypted folder on the server, later S3-compatible object storage ([decision](financial-documents-design.md))
- Docker for reproducible local/test environments

Use a modular monolith; do not introduce microservices prematurely.

## 3. Suggested project structure

```text
app/
  Domain/
    Tenancy/
    Identity/
    Organization/
    Beneficiaries/
    SocialAssessment/
    Assistance/
    Approvals/
    Donations/
    Finance/
    Documents/
    Audit/
  Http/
  Policies/
  Providers/
database/
  migrations/
  seeders/
  factories/
tests/
  Feature/
  Unit/
docs/
```

Each domain owns its models, services, policies, and business rules.

## 4. Non-negotiable engineering rules

1. Never trust a tenant ID from an ordinary request body.
2. Resolve tenant from a trusted hostname/domain mapping or authenticated membership.
3. Enforce tenant scoping in application code and PostgreSQL RLS.
4. Runtime DB role must not be superuser or have `BYPASSRLS`.
5. Prefer separate migration/owner and runtime roles.
6. Set tenant context transaction-locally; never leave tenant state on pooled connections.
7. Use tenant-aware composite foreign keys.
8. Branch authorization is separate from tenant isolation.
9. Multi-table business operations belong in transactional services.
10. Operational cash movements are not double-entry accounting.
11. Never run destructive migration commands against production.
12. Never import passwords, credentials, or unnecessary sensitive data from legacy spreadsheets.

## 5. Milestone plan

| Milestone | Scope | Exit condition |
|---|---|---|
| 1 | Tenant foundation, branches, settings, RLS | PostgreSQL runtime-role isolation tests pass |
| 2 | Users, roles, permissions, branch access | Tenant and branch authorization tests pass |
| 3 | Families, beneficiaries, memberships | Individual/family integrity tests pass |
| 4 | Social assessment and eligibility | Subject XOR and history tests pass |
| 5 | Assistance and configurable approvals | Versioning/distribution tests pass |
| 6 | Basic finance (donors, donations and receipts were postponed) | Cash, posting and access tests pass |
| 7 | Documents, audit, imports, hardening | Privacy, audit, import tests pass |

Do not start Milestone 2 until Milestone 1 passes its acceptance tests.

**Acceptance criterion for Milestones 4 and 5** (approved 2026-12-22): `ACTIVE_FAMILY_MEMBERS_AND_FAMILY_MUST_SHARE_THE_SAME_BRANCH = TRUE`. Social-assessment, eligibility and assistance work must not weaken this rule or add a way around it, and the tests that prove it must keep passing. See section 5 of the database design specification.

## 6. Migration order

**Phase 1:** `tenants`, `branches`, `tenant_settings`, `plans`, `subscriptions`  
**Phase 2:** `users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `user_branch_access`  
**Phase 3:** `families`, `beneficiaries`, `family_members`, `beneficiary_contacts`  
**Phase 4:** `assessment_criteria`, `social_assessments`, `assessment_values`, `beneficiary_classifications`, `beneficiary_classification_assignments`, `eligibility_history`  
**Phase 5:** `approval_workflows`, `approval_workflow_versions`, `approval_workflow_steps`, `assistance_requests`, `assistance_request_revisions`, `assistance_request_items`, `approval_requests`, `approval_actions`, `approval_action_items`, `assistance_approved_items`, `assistance_allocations`, `assistance_allocation_releases`, `assistance_request_closures`, `assistance_request_editors`, `assistance_distributions`, `assistance_distribution_items` (`assistance_types` came with phase 4)  
**Phase 6:** `financial_accounts`, `financial_account_assignments`, `financial_account_events`, `financial_categories`, `financial_transactions`, `financial_closings`, `financial_setups`, `documents`, `document_scans`, `financial_transaction_documents`, `document_events`; postponed: `donors`, `donations`, `donation_allocations`, `donation_receipts`  
**Phase 7:** links from documents to other records, `audit_logs`, import staging/batch tables.

## 7. Milestone 1 — database foundation and tenant isolation

### Objective

Implement only:
- PostgreSQL configuration verification.
- `tenants`, `branches`, `tenant_settings` migrations.
- `Tenant`, `Branch`, `TenantSetting` models.
- Tenant context, resolver, scope, database-context services.
- Tenant-resolution middleware.
- Tenant-aware composite FK.
- RLS policies.
- PostgreSQL isolation tests.
- Developer documentation.

Do not implement users, roles, beneficiaries, assistance, finance, or frontend screens in this milestone.

### Suggested classes

```text
app/Domain/Tenancy/
  Models/Tenant.php
  Models/Branch.php
  Models/TenantSetting.php
  TenantContext.php
  TenantResolver.php
  TenantScope.php
  TenantDatabaseContext.php
  Middleware/ResolveTenant.php
```

Responsibilities:
- `TenantResolver`: resolve tenant from trusted source.
- `TenantContext`: hold current request/job tenant identity.
- `TenantScope`: application-level tenant filtering.
- `TenantDatabaseContext`: establish transaction-local PostgreSQL context safely.
- Middleware: validate resolution and establish context before tenant-owned queries.

A global model scope is not sufficient as the only isolation layer.

## 8. RLS and transaction strategy

PostgreSQL `SET LOCAL` applies only inside the current transaction. Therefore:
- All tenant-owned SQL must execute in the transaction carrying tenant context.
- Explicitly test Laravel connection and transaction lifecycle.
- Do not indiscriminately wrap streaming responses or long-running response generation in transactions.
- Establish and clear context for each queued job.
- Never rely on session-level tenant state with connection pooling.
- Missing context must fail closed.
- Test rollback and cleanup.

Example:

```sql
SELECT set_config('app.current_tenant_id', :tenant_id, true);
```

The third argument makes the setting transaction-local. It must be executed inside the transaction used by subsequent tenant queries.

### Example policy

```sql
ALTER TABLE branches ENABLE ROW LEVEL SECURITY;
ALTER TABLE branches FORCE ROW LEVEL SECURITY;

CREATE POLICY branches_tenant_isolation ON branches
USING (tenant_id = current_setting('app.current_tenant_id', true)::uuid)
WITH CHECK (tenant_id = current_setting('app.current_tenant_id', true)::uuid);
```

Test missing-setting behavior and ensure no unrestricted fallback.

## 9. Database roles and tenant resolution

Use:
- Migration/owner role for schema changes.
- Restricted runtime role for application queries.

Runtime role must not be superuser, must not have `BYPASSRLS`, and should not own protected tables. RLS tests must connect using this runtime role; tests as superuser do not prove isolation.

Tenant resolution occurs before tenant context exists. Use verified hostname/custom-domain mapping or authenticated membership through a narrowly scoped trusted lookup. Do not expose an unrestricted tenant directory and do not treat a client-supplied tenant ID as authorization.

## 10. Tenant-aware foreign keys

Create parent unique constraints:

```sql
ALTER TABLE branches
  ADD CONSTRAINT branches_tenant_id_id_unique UNIQUE (tenant_id, id);
```

Then use composite references:

```sql
FOREIGN KEY (tenant_id, branch_id)
REFERENCES branches (tenant_id, id);
```

Apply to user-branch access, family membership, assessments, assistance, approvals, donations, finance, and document relationships. Review nullable composite FK behavior and `MATCH SIMPLE` semantics intentionally.

## 11. Eloquent relationship examples

```php
// Tenant
public function branches()
{
    return $this->hasMany(Branch::class);
}

// Branch
public function tenant()
{
    return $this->belongsTo(Tenant::class);
}

// Family
public function members()
{
    return $this->hasMany(FamilyMember::class);
}

// Beneficiary
public function familyMemberships()
{
    return $this->hasMany(FamilyMember::class);
}

// AssistanceRequest
public function distributions()
{
    return $this->hasMany(AssistanceDistribution::class);
}
```

Illustrative only; align namespaces, casts, keys, and scopes with the actual codebase.

## 12. Domain service boundaries

Use services for operations spanning multiple records:
- `CreateSocialAssessment`
- `SubmitAssistanceRequest`
- `StartApprovalWorkflow`
- `RecordAssistanceDistribution`
- `PostFinancialTransaction`
- `TransferBetweenFinancialAccounts`
- `RecordDonation`
- `ImportBeneficiaryBatch`

Each service checks authorization/context, validates invariants, opens a transaction, writes records, appends audit events where appropriate, and commits atomically. Keep complex logic out of controllers and model observers.

## 13. Approval versioning

1. Workflow configuration is editable as draft.
2. Publishing creates immutable `approval_workflow_versions`.
3. Steps belong to a specific version.
4. Approval instance references the exact version.
5. Actions reference the instance and actor.
6. Editing a published workflow creates a new version; active requests remain unchanged.

## 14. Financial posting

One row holds a transaction with its source and/or destination account, so a transfer:
- has two different accounts of the same tenant and currency;
- cannot be saved, posted or reversed on one side only.

Posting locks the accounts, checks the balance and gives the number, all in one database transaction. See [finance.md](../finance.md).

Closing of books was moved from part 6B to the beginning of 6C, as a prerequisite for the rest of that part; see the [Milestone 6 notes](../implementation/milestone-6-notes.md).

Posted transactions are immutable; use reversals. Do not claim trial balance, balance sheet, or P&L functionality from the operational cash model.

## 15. Security layers

| Layer | Responsibility |
|---|---|
| Authentication | Verify identity |
| Tenant resolution | Select trusted tenant |
| Tenant membership | Verify user belongs to tenant |
| Permission policy | Verify action permission |
| Branch scope | Verify branch access |
| PostgreSQL RLS | Enforce tenant row isolation |
| Composite FK | Prevent cross-tenant references |
| Audit | Record sensitive business actions |

No single layer replaces the others.

## 16. Testing strategy

Use a real PostgreSQL test database; SQLite is not a substitute for RLS tests.

### Milestone 1 tests
- Tenant A reads its branches.
- Tenant A cannot read Tenant B branches.
- Tenant A cannot insert using Tenant B tenant ID.
- Cross-tenant branch references fail.
- Missing context returns no rows and rejects writes.
- Unknown/inactive tenant is rejected.
- Context is cleared after rollback and request/job completion.
- Duplicate branch code is rejected within a tenant.
- Same branch code can be used by different tenants if that is the selected business rule.

### Domain tests
- Subject XOR constraints.
- Family membership overlap rules.
- Workflow version immutability.
- Distribution limits.
- Donation allocation totals.
- Transfer equality and currency.
- Posted transaction immutability.
- Private document authorization.
- Audit redaction.
- Import duplicate detection and rollback.

## 17. Seeders and Excel import

Seed only development sample tenants and synthetic records. Never seed real beneficiary data into shared development environments.

Excel import pipeline: private upload, batch metadata, column mapping, normalization, validation, duplicate detection, preview/conflict resolution, chunked import, row outcomes, summary report. Never auto-merge based only on similar names. Never import credentials or hidden helper columns.

## 18. Deployment

- Separate development, test, staging, production databases.
- Apply migrations through controlled deployment.
- Back up PostgreSQL and test restores.
- Keep the storage of documents private, and back up its metadata, files and keys.
- Redact sensitive fields in logs.
- Monitor failed jobs and RLS authorization errors.
- Never run `migrate:fresh`, `db:wipe`, or destructive seeders against production.
- Some data migrations require forward fixes rather than rollback.

## 19. Definition of done

A milestone is complete when migrations apply cleanly, models match schema, policies and branch controls are tested, automated tests pass, no secrets/personal data are committed, documentation is updated, and the final report lists changed files, commands, test results, and known limitations.

## 20. Claude Code execution prompt — Milestone 1

> Inspect the repository before changing anything. Identify framework version, database configuration, migration conventions, test setup, and current architecture.
>
> Implement ONLY Milestone 1: PostgreSQL foundation, tenants, branches, tenant settings, tenant context/resolution services, tenant-aware constraints, RLS policies, automated PostgreSQL isolation tests, and concise developer documentation.
>
> Do not implement users, roles, beneficiaries, social assessments, assistance, approvals, donations, finance, documents, or frontend screens.
>
> Do not assume a global ORM scope is sufficient. Use a restricted PostgreSQL runtime role for RLS tests. It must not be superuser or have `BYPASSRLS`; use a separate migration/owner role. Verify transaction-local tenant context, missing-context behavior, rollback, and cleanup.
>
> Tenant resolution must use a trusted mechanism. Do not trust an unauthenticated request tenant ID. Stop and report architectural conflicts or missing prerequisites instead of silently inventing a solution.
>
> Run the relevant tests. Report repository findings, changed files, migration results, DB role configuration, RLS test results, unresolved risks, and readiness for Milestone 2. Never run destructive commands against a non-test database.

## 21. Open decisions

Tenant resolution/custom-domain verification; transaction boundaries for HTTP, jobs, and streaming responses; receipt cardinality; in-kind units/catalog; branch visibility for donors/finance; expense approvals; sensitive-data retention; storage/backup/scanning; timing of full accounting.
