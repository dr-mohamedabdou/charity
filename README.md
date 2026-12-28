# Charity Management SaaS Platform

A multi-tenant platform for independent charities: Laravel 13, PHP 8.3+ and PostgreSQL.

**Status:** Milestone 6 of 7, not ready for real organizations or real money ([what is required first](docs/implementation/pre-go-live-requirements.md)): tenant isolation, access management, families and beneficiaries, social
assessments, classifications, eligibility, assistance requests, approvals and distribution. There are no user-facing pages yet.

- [Setup](docs/implementation/milestone-1-setup.md)
- [Tenant isolation and security](docs/implementation/milestone-1-security.md): read this before adding a table, route or job
- [Identity and access management](docs/iam-architecture.md)
- [Authorization model](docs/authorization-model.md): read this before protecting a route
- [Families and beneficiaries](docs/families-and-beneficiaries.md)
- [Family membership rules](docs/family-membership-rules.md)
- [Social assessments, classifications and eligibility](docs/social-assessments.md)
- [Assistance and approvals](docs/assistance.md)
- [Operational finance](docs/finance.md)
- [Financial documents](docs/documents.md): uploading, scanning, evidence, deleting and restoring; not for real documents yet
- [Architecture documents](docs/architecture/README.md)
- [Required before go-live](docs/implementation/pre-go-live-requirements.md)
