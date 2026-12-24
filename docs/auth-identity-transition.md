# Auth identity architecture: Phase 4

`users` is the permanent Budget account/profile record. Authentication is
solely represented by `auth_identities`, `password_credentials`, and
`user_sessions`; the former singular auth columns on `users` are retired.

`GET /me/auth-methods` is the supported, read-only provider-neutral method
inventory. Existing sign-in, invite acceptance, password reset, email-change,
and sign-in method changes use the authoritative auth tables. Password and
Google can coexist. A change must leave one of those methods available, and
passkeys do not count toward that minimum.

## Deployment boundary

Phase 4A removed legacy fallback/repair and dual-writing while the old columns
were still present. Phase 4B was the destructive forward migration
`20260815_retire_legacy_auth_representation.sql`. It has been applied in
production and squashed into `schema.sql`; the file remains in git history.

Do not deploy a pre-retirement backend against the database; recovery is a
forward fix or a matching pre-migration snapshot restore. The verifier remains
available as a read-only integrity check:

```bash
php scripts/verify_auth_identity_retirement.php --user-id=YOUR_GOOGLE_USER_ID
```

The verifier reports only counts and internal IDs/categories. It never emits
password hashes, provider subjects, tokens, session secrets, Vault keys, or
encrypted financial content. It flags active accounts with no sign-in method,
orphaned auth or session rows, blank password hashes, and duplicate identity
mappings. With `--user-id`, the account must be active and retain a Google
identity or password credential. The report includes its method and session counts.

## Residual legacy references

After Phase 4B, retired-column names may appear only in historical migrations
and transition documentation. Runtime source, current schema, fixtures,
verifiers, and current API/frontend contracts must not depend on them.
