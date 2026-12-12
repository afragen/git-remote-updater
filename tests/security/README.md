# Security regression harness

Regression checks for the mitigations described in
[`SECURITY-REVIEW.md`](../../SECURITY-REVIEW.md). They replay the original
attacks and assert the post-fix behaviour. The harness is offline and
deterministic: `wp_remote_get()` is stubbed to record requests instead of
performing network I/O.

The original vulnerable behaviour is preserved in the git history of this
harness; `SECURITY-REVIEW.md` documents what each scenario used to prove.

## Run

```sh
php tests/security/run-pocs.php
php tests/security/run-pocs.php --verbose   # dump harness state on failure
```

Exit code `0` means every regression check passed. Each scenario runs in its own
PHP process because `Settings::redirect()` and `Updater::update()` end in
`exit()`; evidence is captured by a shutdown handler.

## Layout

| File | Purpose |
|---|---|
| `wp-stubs.php` | Minimal WordPress API stubs, state in `$GLOBALS['poc']`, and the shutdown JSON dump. |
| `cases.php` | One closure per scenario; each drives a plugin handler. |
| `expectations.php` | Asserts the post-fix evidence each scenario must produce. |
| `poc-case.php` | Child-process entry point (`php poc-case.php <scenario>`). |
| `run-pocs.php` | Parent runner: spawns children, parses results, exits non-zero on failure. |

## Scenario map

| Scenario | Finding | Asserts |
|---|---|---|
| `sr01_nonce_only_authz` | GW-1 | A low-privilege user with a valid nonce is rejected (403) and nothing is written. |
| `sr01_admin_allowed` | GW-1 | Positive control: a capable user can still delete a site. |
| `sr02_restful_start_ssrf` | GW-2 | The webhook is rebuilt on the configured host; no request reaches `169.254.169.254`. |
| `sr03_namespace_injection` | GW-3 | A hostile namespace falls back to `github-updater/v1`. |
| `sr04_ref_propagation` | GW-4 (boundary) | A `core.sshCommand` branch is rejected; no webhook is built. |
| `sr05_unbounded_retry` | GW-7 | A failing webhook is retried exactly 3 times, then reported. |
| `sr06_unescaped_output` | GW-8 | `column_default()` / `column_site()` encode stored markup. |
| `sr07_plaintext_key` | GW-4 | The key is masked in the UI (still stored plaintext, a documented residual). |
| `sr08_stale_transient` | GW-5 | Adding and deleting a site invalidates the repo-data transient. |
| `sr10_array_typeerror` | GW-4/GW-9 | Array-shaped input is rejected cleanly (no `TypeError`, no write). |
| `sr11_http_local_allowed` | GW-4 | `http://localhost:8080` is accepted and saved. |
| `sr11_http_public_rejected` | GW-4 | `http://example.com` is rejected with an error notice. |
| `sr12_local_endpoint_scheme` | GW-2 | A local HTTP config keeps its scheme/port and ignores the remote host. |
| `sr12_metadata_rejected` | GW-4 | Metadata/link-local/public HTTP is rejected; loopback/private/`.test`/HTTPS is accepted. |

Note: `phpcs.xml` excludes `/tests/*`, so the harness is not subject to the
project's coding-standard sniffs. All files pass `php -l`.
