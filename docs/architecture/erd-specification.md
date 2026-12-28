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
- Document bytes live in private storage, at first a folder on the server; the database stores metadata and links.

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
  SOCIAL_ASSESSMENTS ||--o{ SOCIAL_ASSESSMENTS : corrects
  SOCIAL_ASSESSMENTS ||--o{ ELIGIBILITY_HISTORY : supports
  ASSESSMENT_CRITERIA ||--|{ ASSESSMENT_CRITERION_VERSIONS : has
  ASSESSMENT_CRITERION_VERSIONS ||--o{ ASSESSMENT_VALUES : asked
  ASSISTANCE_TYPES ||--o{ ELIGIBILITY_HISTORY : concerns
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
    uuid branch_id FK
    uuid researcher_user_id FK
    uuid corrects_assessment_id FK
    date assessment_date
    string status
    decimal total_score
  }
  ASSESSMENT_CRITERIA {
    uuid id PK
    uuid tenant_id FK
    string code
    string applies_to
    boolean is_active
  }
  ASSESSMENT_CRITERION_VERSIONS {
    uuid id PK
    uuid tenant_id FK
    uuid assessment_criterion_id FK
    int version
    string name
    string data_type
    jsonb options
    decimal weight
  }
  ASSESSMENT_VALUES {
    uuid id PK
    uuid tenant_id FK
    uuid social_assessment_id FK
    uuid assessment_criterion_id FK
    uuid criterion_version_id FK
    string data_type
    text value_text
    decimal value_number
    boolean value_boolean
    string value_option
    decimal points
  }
  BENEFICIARY_CLASSIFICATIONS {
    uuid id PK
    uuid tenant_id FK
    string code
    string category
    string name
  }
  BENEFICIARY_CLASSIFICATION_ASSIGNMENTS {
    uuid id PK
    uuid tenant_id FK
    uuid family_id FK
    uuid beneficiary_id FK
    uuid branch_id FK
    uuid classification_id FK
    string category
    date effective_from
    date effective_to
  }
  ELIGIBILITY_HISTORY {
    uuid id PK
    uuid tenant_id FK
    uuid family_id FK
    uuid beneficiary_id FK
    uuid branch_id FK
    uuid assistance_type_id FK
    string assistance_type_name
    uuid social_assessment_id FK
    int decision_number
    string status
    date effective_from
    date expires_at
  }
  ASSISTANCE_TYPES {
    uuid id PK
    uuid tenant_id FK
    string code
    string applies_to
  }
```

For assessments, classification assignments, and eligibility rows, exactly one of `family_id` or `beneficiary_id` must be populated. Enforce this with database `CHECK` constraints; the ERD shows both optional links to express the alternative subject. At most one classification assignment without `effective_to` is allowed per subject and category.

## 7. Assistance and approvals

```mermaid
erDiagram
  TENANTS ||--o{ ASSISTANCE_TYPES : configures
  ASSISTANCE_TYPES ||--o{ ASSISTANCE_REQUESTS : categorizes
  ASSISTANCE_TYPES |o--o{ APPROVAL_WORKFLOWS : uses
  FAMILIES |o--o{ ASSISTANCE_REQUESTS : requests
  BENEFICIARIES |o--o{ ASSISTANCE_REQUESTS : requests
  ASSISTANCE_REQUESTS ||--|{ ASSISTANCE_REQUEST_REVISIONS : asks
  ELIGIBILITY_HISTORY |o--o{ ASSISTANCE_REQUEST_REVISIONS : supports
  ASSISTANCE_REQUEST_REVISIONS ||--o{ ASSISTANCE_REQUEST_ITEMS : lists
  ASSISTANCE_REQUEST_REVISIONS ||--o| APPROVAL_REQUESTS : approval
  APPROVAL_WORKFLOWS ||--o{ APPROVAL_WORKFLOW_VERSIONS : versions
  APPROVAL_WORKFLOW_VERSIONS ||--o{ APPROVAL_WORKFLOW_STEPS : contains
  ROLES ||--o{ APPROVAL_WORKFLOW_STEPS : decides
  APPROVAL_WORKFLOW_VERSIONS ||--o{ APPROVAL_REQUESTS : instantiates
  APPROVAL_REQUESTS ||--o{ APPROVAL_ACTIONS : records
  APPROVAL_WORKFLOW_STEPS ||--o{ APPROVAL_ACTIONS : at
  USERS ||--o{ APPROVAL_ACTIONS : acts
  APPROVAL_ACTIONS ||--o{ APPROVAL_ACTION_ITEMS : lowers
  APPROVAL_REQUESTS ||--o{ ASSISTANCE_APPROVED_ITEMS : approves
  ASSISTANCE_REQUEST_ITEMS ||--o| ASSISTANCE_APPROVED_ITEMS : becomes
  ASSISTANCE_APPROVED_ITEMS ||--o{ ASSISTANCE_ALLOCATIONS : allocated
  ASSISTANCE_REQUESTS ||--o{ ASSISTANCE_DISTRIBUTIONS : fulfilled
  ASSISTANCE_DISTRIBUTIONS |o--o| ASSISTANCE_DISTRIBUTIONS : replaces
  ASSISTANCE_DISTRIBUTIONS ||--|{ ASSISTANCE_DISTRIBUTION_ITEMS : contains
  ASSISTANCE_ALLOCATIONS ||--o{ ASSISTANCE_DISTRIBUTION_ITEMS : delivered
  ASSISTANCE_ALLOCATIONS ||--o{ ASSISTANCE_ALLOCATION_RELEASES : released
  ASSISTANCE_REQUESTS ||--o{ ASSISTANCE_REQUEST_CLOSURES : closed
  ASSISTANCE_REQUESTS ||--o{ ASSISTANCE_REQUEST_EDITORS : edited
  ASSISTANCE_REQUESTS {
    uuid id PK
    uuid tenant_id FK
    uuid branch_id FK
    uuid assistance_type_id FK
    uuid family_id FK
    uuid beneficiary_id FK
    integer request_number
    string status
  }
  ASSISTANCE_REQUEST_REVISIONS {
    uuid id PK
    uuid tenant_id FK
    uuid assistance_request_id FK
    integer revision_number
    uuid eligibility_decision_id FK
    uuid submitted_by_user_id FK
  }
  ASSISTANCE_REQUEST_ITEMS {
    uuid id PK
    uuid tenant_id FK
    uuid revision_id FK
    string kind
    decimal quantity
    string unit
  }
  APPROVAL_WORKFLOWS {
    uuid id PK
    uuid tenant_id FK
    uuid assistance_type_id FK
    string name
    boolean is_active
  }
  APPROVAL_WORKFLOW_VERSIONS {
    uuid id PK
    uuid tenant_id FK
    uuid approval_workflow_id FK
    integer version
    timestamp published_at
  }
  APPROVAL_WORKFLOW_STEPS {
    uuid id PK
    uuid tenant_id FK
    uuid workflow_version_id FK
    integer step_order
    uuid role_id FK
  }
  APPROVAL_REQUESTS {
    uuid id PK
    uuid tenant_id FK
    uuid assistance_request_id FK
    uuid revision_id FK
    uuid workflow_version_id FK
    uuid current_step_id FK
    string status
  }
  APPROVAL_ACTIONS {
    uuid id PK
    uuid tenant_id FK
    uuid approval_request_id FK
    uuid step_id FK
    uuid actor_user_id FK
    string action
  }
  APPROVAL_ACTION_ITEMS {
    uuid id PK
    uuid tenant_id FK
    uuid approval_action_id FK
    uuid request_item_id FK
    decimal quantity
  }
  ASSISTANCE_APPROVED_ITEMS {
    uuid id PK
    uuid tenant_id FK
    uuid approval_request_id FK
    uuid request_item_id FK
    decimal approved_quantity
    decimal allocated_quantity
  }
  ASSISTANCE_ALLOCATIONS {
    uuid id PK
    uuid tenant_id FK
    uuid approved_item_id FK
    uuid branch_id FK
    decimal quantity
    decimal delivered_quantity
    decimal released_quantity
  }
  ASSISTANCE_ALLOCATION_RELEASES {
    uuid id PK
    uuid tenant_id FK
    uuid allocation_id FK
    decimal quantity
    uuid released_by_user_id FK
  }
  ASSISTANCE_REQUEST_EDITORS {
    uuid id PK
    uuid tenant_id FK
    uuid assistance_request_id FK
    uuid user_id FK
  }
  ASSISTANCE_REQUEST_CLOSURES {
    uuid id PK
    uuid tenant_id FK
    uuid assistance_request_id FK
    uuid closed_by_user_id FK
  }
  ASSISTANCE_DISTRIBUTIONS {
    uuid id PK
    uuid tenant_id FK
    uuid assistance_request_id FK
    uuid branch_id FK
    string kind
    date distributed_on
    uuid recipient_beneficiary_id FK
    uuid replaces_distribution_id FK
    timestamp reversed_at
    date reversed_on
    int closings_before
    string reversal_kind
    date returned_on
  }
  ASSISTANCE_DISTRIBUTION_ITEMS {
    uuid id PK
    uuid tenant_id FK
    uuid distribution_id FK
    uuid allocation_id FK
    decimal quantity
  }
```

A request has one round of approval for each revision submitted. Rounds keep the immutable workflow version used at initiation. MVP approval scope is assistance requests; expense approval is not included.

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
  BRANCHES |o--o{ FINANCIAL_ACCOUNTS : holds
  FINANCIAL_ACCOUNTS ||--o{ FINANCIAL_ACCOUNT_ASSIGNMENTS : opened_to
  USERS ||--o{ FINANCIAL_ACCOUNT_ASSIGNMENTS : uses
  FINANCIAL_ACCOUNTS ||--o{ FINANCIAL_ACCOUNT_EVENTS : records
  TENANTS ||--o{ FINANCIAL_CLOSINGS : closes
  USERS ||--o{ FINANCIAL_CLOSINGS : decides
  TENANTS ||--o| FINANCIAL_SETUPS : starts
  FINANCIAL_CATEGORIES ||--o{ FINANCIAL_SETUPS : assistance_and_refunds
  ASSISTANCE_DISTRIBUTIONS |o--o{ FINANCIAL_TRANSACTIONS : paid_by
  FINANCIAL_ACCOUNTS |o--o{ FINANCIAL_TRANSACTIONS : source
  FINANCIAL_ACCOUNTS |o--o{ FINANCIAL_TRANSACTIONS : destination
  FINANCIAL_CATEGORIES |o--o{ FINANCIAL_TRANSACTIONS : categorizes
  FINANCIAL_TRANSACTIONS |o--o{ FINANCIAL_TRANSACTIONS : reverses
  FINANCIAL_ACCOUNTS {
    uuid id PK
    uuid tenant_id FK
    uuid branch_id FK
    string code
    string type
    string currency
    boolean allows_overdraft
    boolean is_active
  }
  FINANCIAL_ACCOUNT_ASSIGNMENTS {
    uuid id PK
    uuid tenant_id FK
    uuid financial_account_id FK
    uuid user_id FK
    boolean is_custodian
    timestamp ended_at
  }
  FINANCIAL_ACCOUNT_EVENTS {
    uuid id PK
    uuid tenant_id FK
    uuid financial_account_id FK
    string event
    string reason
  }
  FINANCIAL_SETUPS {
    uuid id PK
    uuid tenant_id FK
    date starts_on
    uuid assistance_category_id FK
    uuid refund_category_id FK
    uuid set_up_by_user_id FK
  }
  FINANCIAL_CLOSINGS {
    uuid id PK
    uuid tenant_id FK
    int number
    date closed_through
    string reason
    int last_transaction_number
    timestamp locked_at
    uuid closed_by_user_id FK
  }
  FINANCIAL_CATEGORIES {
    uuid id PK
    uuid tenant_id FK
    string code
    string direction
  }
  FINANCIAL_TRANSACTIONS {
    uuid id PK
    uuid tenant_id FK
    string type
    string status
    int transaction_number
    date transaction_date
    decimal amount
    string currency
    uuid source_account_id FK
    uuid destination_account_id FK
    uuid category_id FK
    uuid branch_id FK
    string method
    string counterparty_name
    uuid reverses_transaction_id FK
    uuid assistance_distribution_id FK
    string reversal_kind
    string reversal_reason
    uuid client_reference
    int version
    uuid recorded_by_user_id FK
    uuid posted_by_user_id FK
  }
```

A transfer has both accounts in one row. A reversal has the same type and amount as its original and the opposite accounts; at most one that is not cancelled exists for each transaction. A delivery of money has one payment, and its reversal one more transaction. Balances are the sum of posted transactions and are not stored. This is not a general ledger.

## 10. Documents and audit

For financial transactions, [the approved design](financial-documents-design.md) replaces the general link shown here by a table of its own.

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

Open decisions: receipt cardinality/reissue rules; expense approvals; in-kind catalogue and stock; branch visibility for donors and finance; whether allocation targets need dedicated funds/program tables.
