# Invariants

These rules hold across every stage, route, and optional integration in Aperture Core.

1. **Session isolation:** A client credential grants access only to its bound session and that session's authorized media.
2. **No public photograph URLs:** Originals, proofs, finals, and archives stored by Aperture reside outside public web directories and are served only through authenticated PHP responses with private `no-store` cache headers.
3. **Immutable selection revisions:** Submitting favorites freezes the selected asset IDs, client notes, included image allowance, and timestamp into a read-only revision. Opening a subsequent revision requires explicit photographer action.
4. **Explicit release gate:** Unlocking final downloads, including revealing an external transfer link, requires all six conditions together:
   - Matching session and client identity
   - Current approved selection revision
   - Final photographs matched to approved proofs or added explicitly by the photographer
   - Confirmed settled balance with no unresolved refund or payment hold
   - Explicit photographer release authorization
   - Active, unrevoked client access
5. **Independent payment verification:** Client browser redirects after external checkout do not alter ledger balances or unlock downloads. Payment state changes only through direct photographer recording or verified server-to-server invoice lookups. Payment card details do not enter Aperture.
6. **Non-destructive plugin lifecycle:** Deactivating the plugin deletes no database tables, settings, or photographs. Uninstall removes them only on explicit opt-in.
