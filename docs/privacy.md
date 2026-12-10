# Privacy model

## Account privacy states

| State | Meaning | Allowed next state |
| --- | --- | --- |
| `vault_setup_required` | New account has no usable financial authority until Vault setup succeeds. | `encrypted` |
| `encrypted` | Encrypted records are authoritative. | none |

New accounts default to `vault_setup_required`. Vault setup initializes the
encrypted sync cursor and changes the account to `encrypted` in one database
transaction. Historical migration artifacts remain only for auditability.

## What is protected

For encrypted accounts, financial records, relationships, and domain meaning
are represented in browser-encrypted ciphertext. The backend stores opaque
record metadata, IVs, ciphertext, revisions, sync sequences, tombstones, and
opaque operational metadata. It does not store financial plaintext in the
encrypted-record tables.

The backend also stores wrapped Vault-key material. It never receives the raw
Vault key, passphrase, recovery secret, or decrypted financial data.

## What the backend can observe

The service can observe authenticated account/session metadata, privacy state,
Vault and record identifiers, envelope version, record revision, IV and
ciphertext size, sync sequence, deletion state, timestamps, and safe
operational metadata. Ciphertext length is
accepted metadata leakage for the current envelope format.

Operational and audit metadata must use the approved allow-list. Request and
response bodies, financial field values, secrets, raw keys, and ciphertext are
not written to logs or audit metadata.

## Recovery and operator limits

Plaintext financial HTTP routes and the user migration workflow are retired.
Historical migration SQL remains in `migrations/` for auditability; it is not
reachable through user routes. The legacy plaintext financial tables have been
dropped from the live schema.

Authentication recovery and Vault recovery are separate. Changing or resetting
the normal account login credential does not unlock the Vault. Vault recovery is
controlled by the user's Recovery Code, followed by creation of a new Vault
passphrase. Losing both Vault credentials makes the financial data
unrecoverable by the service or operator. A new browser must authenticate and
then unlock the Vault locally; signing in alone does not authorize financial
plaintext.

New Vault passphrases require at least 12 characters and reject obvious common
words and repeated patterns. The passphrase wrapper uses PBKDF2-HMAC-SHA-256 at
600,000 iterations, but anyone who obtains the wrapped Vault material can still
attempt offline guesses. Protection therefore depends partly on the entropy of
the user's Vault passphrase.

Passphrase and Recovery Code rotation replaces only the selected wrapper around
the same Vault key. The old credential stops working against the live account
immediately, but historical snapshots may retain the old wrapper until the
seven-snapshot retention boundary expires. Rotation is not historical-copy
erasure.

Device revocation blocks future authenticated sync and signs the session out;
it cannot erase secrets or plaintext already learned by that device.

Production uses daily Lightsail automatic instance snapshots with the latest
seven retained; MariaDB is on the snapshotted instance disk. Removing live
plaintext does not remove historical snapshot copies until the retention
boundary expires.

## Browser trust boundary

The browser decrypts encrypted financial data and holds the usable Vault key
only in runtime memory. A malicious browser extension or future JavaScript
deployment could capture secrets or plaintext while the application is
unlocked. This design protects stored backend/database/backup data from
ordinary operator access; it is not an independently distributed-client trust
model.
