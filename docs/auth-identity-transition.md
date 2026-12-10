# Auth identity architecture: Phase 4

`users` is the permanent Budget account/profile record. Authentication is
solely represented by `auth_identities`, `password_credentials`, and
`user_sessions`; the former singular auth columns on `users` are retired.

`GET /me/auth-methods` is the supported, read-only provider-neutral method
inventory. Existing sign-in, invite acceptance, password reset, email-change,
and password-to-Google conversion flows use the authoritative auth tables.
Multi-method mutations and Apple support remain intentionally unavailable.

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
password hashes, provider subjects, tokens, sessions secrets, Vault keys, or
encrypted financial content. It blocks on active accounts with zero or multiple
methods, orphaned auth/session rows, blank password hashes, and duplicate
identity mappings.

The known Google account must remain active with exactly one nonblank Google
identity, no password credential under the current singular product behavior,
and unchanged session ownership on the same `users.id`.

## Residual legacy references

After Phase 4B, retired-column names may appear only in historical migrations
and transition documentation. Runtime source, current schema, fixtures,
verifiers, and current API/frontend contracts must not depend on them.
