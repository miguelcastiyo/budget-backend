# Historical plaintext migration

The plaintext-to-encrypted account migration workflow is retired. It is not a
supported user flow, has no public endpoints, and is not constructed by the
runtime application.

Historical migration SQL remains in `migrations/` for auditability and
deployment-history review. Supported accounts use only:

```text
vault_setup_required -> encrypted
```

Fresh-account setup, interrupted Vault initialization, passphrase recovery, and
Quick Unlock operate entirely within that lifecycle. The plaintext financial
and migration tables have been dropped from the live schema; copies may still
exist in historical snapshots until the snapshot-retention boundary expires.
