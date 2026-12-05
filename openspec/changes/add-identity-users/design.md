## Context

The identity.users package establishes table widths and dispositions. Its column profiles establish literal kinds only. Foundation users are provisioned globally and gain access through tenant-local membership.

## Decisions

- Import from an already authorized tenant context, with ten offset readers for one source installation and immutable snapshot. The trusted caller may supply a confirmed one-based integer-ID position for plenty_user. The default has no confirmed position. A source schema with a different mapping must use a distinct input revision when reprocessing deferred rows. An integer or ASCII digit string represents a nonnegative ID. Remove leading zeros, represent zero as 0, and defer canonical IDs exceeding 255 digits. The package establishes no display or contact attributes.
- Store a historical identity in Identity, independent of login users. Only its source and canonical ID are projected. Core Import associates the target ID with the fingerprint and checkpoint. The private source holds all unresolved positions and history. Excluded tables need only location and disposition, including for duplicate identical occurrences.
- Widths in table order are plenty_user 80, oauth_access_tokens 9, oauth_refresh_tokens 4, oauth_clients 10, hydra_oauth_client 7, plenty_customer_external_access 5, plenty_user_discourse 4, plenty_user_copy_1412157172 68, plenty_login_monitor 6 and plenty_authorized_users 8.
- Use the existing HistoricalRows contract with repeat tracking for plenty_user. Record fixed dispositions through a separate HistoricalRowDispositions contract. Both paths declare the checkpoint dependency on source-table provenance, including for empty streams.
- Register identity.me.read in the permission catalog. Provisioning assigns it separately. Rollback clears the identity import streams when removing their targets and preserves explicit permission grants. The self operation uses the authenticated principal and resolved tenant and requires no user selector. It does not expose historical IDs or login attributes.

## Sources

identity.users reviewed queue, structure-manifest.json and column-profiles.json establish the dispositions and widths. The core-import delta and erp-foundation spec define replay, tenant access and response envelopes.
