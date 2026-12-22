# Entity Relationship Diagram (ERD) Specification
## Charity Management SaaS Platform

**Version:** 1.0 — reconstructed project baseline  
**Notation:** Mermaid ER diagrams | **Database:** PostgreSQL

## 1. Modeling rules

- Each independent charity is a tenant.
- Tenant-owned relationships use tenant-aware composite foreign keys where practical.
- Branch authorization is distinct from tenant isolation.
- Assessments, classification assignments, eligibility records, and assistance requests target exactly one family or one individual.
- Approval requests reference immutable workflow versions.
- Finance lines represent operational cash movements, not double-entry journals.
- Document bytes live in private object storage; the database stores metadata and links.

## 2. High-level domains

```mermaid
erDiagram
  TENANTS ||--o{ BRANCHES : contains
  TENANTS ||--o{ USERS : owns
  TENANTS ||--o{ FAMILIES : registers
  TENANTS ||--o{ BENEFICIARIES : registers
  TENANTS ||--o{ DONORS : records
  TENANTS ||--o{ ASSISTANCE_TYPES : configures
  TENANTS ||--o{ FINANCIAL_ACCOUNTS : owns
```

## 3. Tenant and branch structure

```mermaid
erDiagram
  TENANTS ||--o{ BRANCHES : has
  TENANTS ||--o{ TENANT_SETTINGS : configures
  TENANTS ||--o{ SUBSCRIPTIONS : subscribes
  PLANS ||--o{ SUBSCRIPTIONS : defines
  TENANTS {
    uuid id PK
    string name
    string slug UK
    string status
  }
  BRANCHES {
    uuid id PK
    uuid tenant_id FK
    string code
    string name
  }
  TENANT_SETTINGS {
    uuid id PK
    uuid tenant_id FK
    string setting_key
    jsonb setting_value
  }
  PLANS {
    uuid id PK
    string code UK
    string name
  }
  SUBSCRIPTIONS {
    uuid id PK
    uuid tenant_id FK
    uuid plan_id FK
    string status
  }
```

A tenant has many branches and historical subscriptions; settings are stored as one row per key, unique within a tenant (changed 2026-12-22). Plans are platform-level definitions.

## 4. Identity and access

```mermaid
erDiagram
  TENANTS ||--o{ USERS : owns
  TENANTS ||--o{ ROLES : defines
  USERS ||--o{ USER_ROLES : assigned
  ROLES ||--o{ USER_ROLES : includes
  ROLES ||--o{ ROLE_PERMISSIONS : grants
  PERMISSIONS ||--o{ ROLE_PERMISSIONS : mapped
  USERS ||--o{ USER_BRANCH_ACCESS : scoped
  BRANCHES ||--o{ USER_BRANCH_ACCESS : grants
  BRANCHES |o--o{ USERS : home_branch
  USERS {
    uuid id PK
    uuid tenant_id FK
    uuid branch_id FK
    string email
    boolean is_active
    boolean organization_wide_access
  }
  ROLES {
    uuid id PK
    uuid tenant_id FK
    string code
    string name
    boolean is_system
  }
  PERMISSIONS {
    uuid id PK
    string code UK
  }
  USER_ROLES {
    uuid id PK
    uuid tenant_id FK
    uuid user_id FK
    uuid role_id FK
  }
  ROLE_PERMISSIONS {
    uuid id PK
    uuid tenant_id FK
    uuid role_id FK
    uuid permission_id FK
  }
  USER_BRANCH_ACCESS {
    uuid id PK
    uuid tenant_id FK
    uuid user_id FK
    uuid branch_id FK
  }
```

Permission catalogue entries may be platform-defined; role assignments remain tenant-scoped. Organization-wide scope is the explicit `organization_wide_access` flag on the user; the home branch grants no access.

## 5. Families and beneficiaries

```mermaid
erDiagram
  TENANTS ||--o{ FAMILIES : owns
  TENANTS ||--o{ BENEFICIARIES : owns
  BRANCHES ||--o{ FAMILIES : manages
  BRANCHES ||--o{ BENEFICIARIES : manages
  FAMILIES ||--o{ FAMILY_MEMBERS : contains
  BENEFICIARIES ||--o{ FAMILY_MEMBERS : joins
  BENEFICIARIES ||--o{ BENEFICIARY_CONTACTS : has
  FAMILIES {
    uuid id PK
    uuid tenant_id FK
    uuid branch_id FK
    string family_code
    string name
    string status
  }
  BENEFICIARIES {
    uuid id PK
    uuid tenant_id FK
    uuid branch_id FK
    string beneficiary_code
    string full_name
    string national_id
    string status
  }
  FAMILY_MEMBERS {
    uuid id PK
    uuid tenant_id FK
    uuid family_id FK
    uuid beneficiary_id FK
    uuid branch_id FK
    uuid active_branch_id FK
    string relationship
    boolean is_head
    date started_at
    date ended_at
  }
  BENEFICIARY_CONTACTS {
    uuid id PK
    uuid tenant_id FK
    uuid beneficiary_id FK
    string contact_type
    string contact_value
    boolean is_primary
  }
```

Families have many membership records; beneficiaries may have historical memberships. A beneficiary has at most one membership with no `ended_at`, and a family at most one such membership with `is_head`; partial unique indexes enforce both. A family and its active members share one branch, enforced by composite foreign keys on `active_branch_id`, which is null once a membership ends. Memberships are never deleted; see the membership rule in the database design specification.

## 6. Social assessment and eligibility

```mermaid
erDiagram
  TENANTS ||--o{ SOCIAL_ASSESSMENTS : owns
  FAMILIES ||--o{ SOCIAL_ASSESSMENTS : assessed
  BENEFICIARIES ||--o{ SOCIAL_ASSESSMENTS : assessed
  USERS ||--o{ SOCIAL_ASSESSMENTS : researches
  SOCIAL_ASSESSMENTS ||--o{ ASSESSMENT_VALUES : records
  ASSESSMENT_CRITERIA ||--o{ ASSESSMENT_VALUES : evaluates
  TENANTS ||--o{ ASSESSMENT_CRITERIA : configures
  TENANTS ||--o{ BENEFICIARY_CLASSIFICATIONS : defines
  BENEFICIARY_CLASSIFICATIONS ||--o{ BENEFICIARY_CLASSIFICATION_ASSIGNMENTS : assigned
  FAMILIES ||--o{ BENEFICIARY_CLASSIFICATION_ASSIGNMENTS : classified
  BENEFICIARIES ||--o{ BENEFICIARY_CLASSIFICATION_ASSIGNMENTS : classified
  FAMILIES ||--o{ ELIGIBILITY_HISTORY : eligibility
  BENEFICIARIES ||--o{ ELIGIBILITY_HISTORY : eligibility
  SOCIAL_ASSESSMENTS {
    uuid id PK
    uuid tenant_id FK
    uuid family_id FK
    uuid beneficiary_id FK
    uuid researcher_user_id FK
    date assessment_date
  }
  ASSESSMENT_CRITERIA {
    uuid id PK
    uuid tenant_id FK
    string code
    string data_type
  }
  ASSESSMENT_VALUES {
    uuid id PK
    uuid tenant_id FK
    uuid social_assessment_id FK
    uuid assessment_criterion_id FK
    string value
  }
  BENEFICIARY_CLASSIFICATIONS {
    uuid id PK
    uuid tenant_id FK
    string name
  }
  BENEFICIARY_CLASSIFICATION_ASSIGNMENTS {
    uuid id PK
    uuid tenant_id FK
    uuid family_id FK
    uuid beneficiary_id FK
    uuid classification_id FK
  }
  ELIGIBILITY_HISTORY {
    uuid id PK
    uuid tenant_id FK
    uuid family_id FK
    uuid beneficiary_id FK
    boolean is_eligible
  }
```

For assessments, classification assignments, and eligibility rows, exactly one of `family_id` or `beneficiary_id` must be populated. Enforce this with database `CHECK` constraints; the ERD shows both optional links to express the alternative subject.

## 7. Assistance and approvals

```mermaid
erDiagram
  TENANTS ||--o{ ASSISTANCE_TYPES : configures
  ASSISTANCE_TYPES ||--o{ ASSISTANCE_REQUESTS : categorizes
  FAMILIES ||--o{ ASSISTANCE_REQUESTS : requests
  BENEFICIARIES ||--o{ ASSISTANCE_REQUESTS : requests
  ASSISTANCE_REQUESTS ||--o{ ASSISTANCE_DISTRIBUTIONS : fulfilled
  ASSISTANCE_REQUESTS ||--o| APPROVAL_REQUESTS : approval
  APPROVAL_WORKFLOWS ||--o{ APPROVAL_WORKFLOW_VERSIONS : versions
  APPROVAL_WORKFLOW_VERSIONS ||--o{ APPROVAL_WORKFLOW_STEPS : contains
  APPROVAL_WORKFLOW_VERSIONS ||--o{ APPROVAL_REQUESTS : instantiates
  APPROVAL_REQUESTS ||--o{ APPROVAL_ACTIONS : records
  USERS ||--o{ APPROVAL_ACTIONS : acts
  ASSISTANCE_REQUESTS {
    uuid id PK
    uuid tenant_id FK
    uuid assistance_type_id FK
    uuid family_id FK
    uuid beneficiary_id FK
    string status
  }
  ASSISTANCE_DISTRIBUTIONS {
    uuid id PK
    uuid tenant_id FK
    uuid assistance_request_id FK
    decimal amount
    decimal quantity
  }
  APPROVAL_WORKFLOWS {
    uuid id PK
    uuid tenant_id FK
    uuid assistance_type_id FK
    string name
  }
  APPROVAL_WORKFLOW_VERSIONS {
    uuid id PK
    uuid tenant_id FK
    uuid approval_workflow_id FK
    integer version_number
  }
  APPROVAL_WORKFLOW_STEPS {
    uuid id PK
    uuid tenant_id FK
    uuid workflow_version_id FK
    integer step_order
  }
  APPROVAL_REQUESTS {
    uuid id PK
    uuid tenant_id FK
    uuid workflow_version_id FK
    uuid assistance_request_id FK
  }
  APPROVAL_ACTIONS {
    uuid id PK
    uuid tenant_id FK
    uuid approval_request_id FK
    uuid actor_user_id FK
    string action
  }
```

Approval instances preserve the immutable workflow version used at initiation. MVP approval scope is assistance requests; expense approval is not included.

## 8. Donors and donations

```mermaid
erDiagram
  TENANTS ||--o{ DONORS : records
  DONORS ||--o{ DONATIONS : contributes
  DONATIONS ||--o{ DONATION_ALLOCATIONS : allocated
  DONATIONS ||--o{ DONATION_RECEIPTS : receipted
  BRANCHES ||--o{ DONATIONS : received_at
  DONORS {
    uuid id PK
    uuid tenant_id FK
    string donor_code
    string donor_type
  }
  DONATIONS {
    uuid id PK
    uuid tenant_id FK
    uuid branch_id FK
    uuid donor_id FK
    string donation_type
    decimal amount
    string currency
    string in_kind_description
    decimal in_kind_quantity
  }
  DONATION_ALLOCATIONS {
    uuid id PK
    uuid tenant_id FK
    uuid donation_id FK
    string allocation_target_type
    decimal allocated_amount
  }
  DONATION_RECEIPTS {
    uuid id PK
    uuid tenant_id FK
    uuid donation_id FK
    string receipt_number
  }
```

Receipt cardinality remains a business decision. In-kind donations require description and quantity; valuation is optional.

## 9. Basic finance

```mermaid
erDiagram
  TENANTS ||--o{ FINANCIAL_ACCOUNTS : owns
  FINANCIAL_ACCOUNTS ||--o{ FINANCIAL_TRANSACTION_LINES : moves
  FINANCIAL_TRANSACTIONS ||--|{ FINANCIAL_TRANSACTION_LINES : contains
  TENANTS ||--o{ EXPENSE_CATEGORIES : defines
  EXPENSE_CATEGORIES ||--o{ EXPENSES : categorizes
  FINANCIAL_TRANSACTIONS ||--o| EXPENSES : pays
  FINANCIAL_ACCOUNTS {
    uuid id PK
    uuid tenant_id FK
    uuid branch_id FK
    string account_type
    string currency
  }
  FINANCIAL_TRANSACTIONS {
    uuid id PK
    uuid tenant_id FK
    string transaction_type
    string status
  }
  FINANCIAL_TRANSACTION_LINES {
    uuid id PK
    uuid tenant_id FK
    uuid financial_transaction_id FK
    uuid financial_account_id FK
    string direction
    decimal amount
  }
  EXPENSE_CATEGORIES {
    uuid id PK
    uuid tenant_id FK
    string name
  }
  EXPENSES {
    uuid id PK
    uuid tenant_id FK
    uuid category_id FK
    uuid financial_transaction_id FK
    decimal amount
  }
```

Transaction lines are operational movements. Transfers must have equal in/out totals in the same currency. This is not a general ledger.

## 10. Documents and audit

```mermaid
erDiagram
  TENANTS ||--o{ DOCUMENTS : owns
  USERS ||--o{ DOCUMENTS : uploads
  DOCUMENTS ||--o{ DOCUMENT_LINKS : linked
  TENANTS ||--o{ AUDIT_LOGS : records
  USERS ||--o{ AUDIT_LOGS : performs
  DOCUMENTS {
    uuid id PK
    uuid tenant_id FK
    uuid uploaded_by FK
    string storage_key
    string mime_type
    bigint size_bytes
  }
  DOCUMENT_LINKS {
    uuid id PK
    uuid tenant_id FK
    uuid document_id FK
    string entity_type
    uuid entity_id
  }
  AUDIT_LOGS {
    uuid id PK
    uuid tenant_id FK
    uuid actor_user_id FK
    string action
    string subject_type
    uuid subject_id
  }
```

For polymorphic document links, enforce tenant consistency and authorization in application services; prefer explicit link tables for highly sensitive entities.

## 11. Cross-tenant integrity

For each tenant-owned parent, create `UNIQUE (tenant_id,id)` and use composite child FKs, for example:

```sql
ALTER TABLE branches
  ADD CONSTRAINT branches_tenant_id_id_unique UNIQUE (tenant_id, id);

ALTER TABLE users
  ADD CONSTRAINT users_branch_tenant_fk
  FOREIGN KEY (tenant_id, branch_id)
  REFERENCES branches (tenant_id, id);
```

Apply the pattern to family, beneficiary, assistance, donation, account, and document relationships. Review nullable composite FK behavior deliberately.

## 12. Implementation notes and open decisions

ERD cardinalities do not replace checks, unique constraints, composite FKs, or service-level transactional invariants. RLS protects tenant boundaries but does not replace branch authorization.

Open decisions: receipt cardinality/reissue rules; expense approvals; in-kind item/unit conventions; branch visibility for donors and finance; whether allocation targets need dedicated funds/program tables.
