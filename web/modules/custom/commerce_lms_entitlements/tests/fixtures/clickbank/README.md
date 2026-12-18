# ClickBank recurring evidence fixtures

`manifest.json` inventories evidence required by implementation step 1. There
are currently **zero captured provider fixtures**. Missing cases are not tests
that passed, and the manifest is not a ClickBank wire-format schema.

See the [step 1 contract and policy record](../../../../../../../docs/clickbank_step_1_contract_and_policy_2026-12-17.md)
for policy decisions, contract questions, sources, and completion criteria.

For an actual sanitized capture, add its evidence bundle and record:

- scenario ID, source endpoint/request shape, HTTP status, capture timestamp,
  relevant response headers, and test/live origin;
- product terms and the observed result, including corresponding INS/API data;
- consistently replaced buyer emails, vendor, subscription/payment identifiers,
  and cross-references, preserving the original types, nesting, and nulls;
- the proven parent/payment linkage and paid-period source, or the remaining
  uncertainty. Redacting identifiers must not erase the relationship being tested.

Use test identities wherever possible. Keep raw captures, credentials, cookies,
authorization headers, INS secrets, account tokens, and customer data outside
the repository. Do not commit encrypted original notifications; prepare sanitized
decrypted payloads and recreate decoder envelopes later with a test-only secret.
Review every bundle before committing it. Use example.invalid for replaced emails.

`captured_fixtures` entries must reference existing sanitized files and their
provenance. Do not populate this array with generated examples. Later unit tests
can use explicitly synthetic scenarios in a separate directory once the internal
policy is approved. The approved normalized coverage cases now run separately in
`tests/check-clickbank-coverage-policy.php`; they are synthetic and do not populate
this inventory. Missing or unobservable provider cases remain open with their reason.
