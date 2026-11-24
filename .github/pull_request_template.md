**Requirement ID(s) / ticket:**

**What changed**

**Review checklist**

- [ ] Money: integer minor units only, rules reused from `app/Domain/Money`, test vectors added
- [ ] Tenant scope: `business_id` scope applied, RLS policy and cross-tenant test for new tables
- [ ] Offline: works offline where required; idempotent; delayed and concurrent sync considered
- [ ] Permissions: enforced on the server (and on the device where relevant)
- [ ] Audit log: entries written for money, stock and permission changes
- [ ] Append-only tables never updated or deleted
- [ ] Strings translated; no hard-coded user-facing text
- [ ] Migrations are additive (expand, then contract in a later release)
- [ ] Tests written first and passing on PostgreSQL
