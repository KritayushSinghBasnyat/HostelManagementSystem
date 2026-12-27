# Phase 2 isolated QA notes

- userlog.userIp is present in the live/schema-only export and referenced by application code, but is absent from the checked-in base schema. Preserve this known discrepancy for investigation; do not change the column during QA setup.
- No application data or account rows were copied into the test database.
- No schema constraints were modified during isolated-copy setup.