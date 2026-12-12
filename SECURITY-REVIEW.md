# Security Review — Git Remote Updater

| | |
|---|---|
| **Reviewed version** | 3.2.0 (`git-remote-updater.php` header) |
| **Branch** | `develop` |
| **Review date** | 2026-12-12 |
| **Scope** | This repository: plugin bootstrap, all `src/Git_Remote_Updater/` classes, JS/CSS assets, Composer metadata, GitHub workflows |
| **Out of scope** | The companion **Git Updater** plugin (`Fragen\Git_Updater`), where git actually executes; WordPress core; the git hosts |
| **Method** | Manual source audit, threat modelling, and an offline PoC harness (`tests/security/`) |
| **Deliverable** | Findings + reproducible PoCs. **No production-code fixes were applied in this pass**; remediation is guidance only. |

> **Remediation status (2026-12-12):** GW-1 … GW-11 are fixed in the
> `[unreleased]` change set. The PoC harness was inverted into a regression
> suite (`tests/security/`, 14/14 passing). Residual/accepted items are called
> out in the individual findings (GW-2 configured-host trust, GW-4 header-auth
> transport). Line references below describe the pre-fix 3.2.0 tree.

---

## 1. Executive summary

Git Remote Updater is **not** an update installer. It never invokes git, downloads
or extracts archives, or writes plugin/theme files. It is a **REST-webhook broker**:
a controller WordPress site stores one or more `{site, api_key}` pairs, asks each
remote site's Git Updater REST API for its repository catalogue, builds webhook
URLs, and issues server-side `wp_remote_get()` requests that tell the remotes to
update themselves.

That architecture removes the largest class of WordPress plugin risk here: there
is **no shell, git, unzip, or filesystem attack surface in this repository at all**
(confirmed by search and by the PoC harness). The unauthenticated attack surface
is effectively nil — no AJAX endpoints, no REST routes, no cron, no shortcodes,
no uploads, no SQL queries.

The real risk concentrates in four places:

1. **Authorization is inferred from nonces.** No handler in the plugin calls
   `current_user_can()`. Three privileged, state-changing handlers verify a nonce
   and proceed. Nonces prove intent, not capability — a nonce leak elsewhere turns
   into "add a site", "delete a site", or "force a fleet update". The settings
   handler also exits before WordPress core's Settings API can enforce its own
   capability check.
2. **Remote data is trusted to direct outbound requests.** A configured remote
   (or anyone who can MITM an `http://` site) controls `restful_start`, which
   becomes the base URL for a controller-side `wp_remote_get()`. That is a real
   SSRF primitive on the controller — notably, the README recommends running the
   controller from a local development install, which raises the value of that
   SSRF.
3. **The REST API key is a plaintext bearer secret.** It is stored in a site
   option, printed in the admin list table, sent as a `?key=` query parameter, and
   cleartext `http://` site URLs were accepted (now allowed only for local/private
   hosts). Possession of the key is equivalent
   to the ability to force `override=true` updates on the target.
4. **The plugin is only the trigger; the sister plugin is where the sharp edges
   are.** `slug`, `type`, `branch`, and `tag` from remote JSON are forwarded to
   the target's Git Updater webhook with only URL encoding. If that handler
   constructs git commands unsafely, this plugin is the propagation path. That
   codebase must be audited separately (checklist in §8).

Overall posture: the local code is small, defensive in most places, and free of
the usual fatal WordPress plugin patterns. The gaps are concentrated in
**authorization defense-in-depth**, **trust in remote-supplied URLs**, and
**secret handling** — all fixable with localized changes.

### Findings at a glance

| ID | Severity | Title |
|---|---|---|
| GW-1 | **Medium** | State-changing handlers authorize on nonces alone (no capability check) |
| GW-2 | **Medium** (High in internal/cloud deployments) | Remote-supplied `restful_start` controls controller-side request (SSRF) |
| GW-3 | **Low–Medium** | Remote `namespace` injected into credentialed request path |
| GW-4 | **Medium** | REST API key handled as plaintext (partially fixed: UI masking + HTTPS, HTTP for local hosts) |
| GW-5 | Low | Repo-data transient never invalidated on configuration change |
| GW-6 | Low | Remote-controlled markup rendered via `wp_kses_post` |
| GW-7 | Low | Unbounded retry loop on transport errors |
| GW-8 | Low | No output encoding in list-table columns |
| GW-9 | Low | Type-juggling / inconsistent failure modes in admin handlers |
| GW-10 | Info | Dead `list_directory()` glob helper |
| GW-11 | Info–Low | Release workflow action pinning (fixed) |

Severity reflects **this plugin as deployed**, with preconditions stated per
finding. Several findings become materially worse in specific environments
(controller on an internal network, `http://` remote, multsite network admin).

---

## 2. Architecture and trust boundaries

```
┌──────────────────┐        admin POST (nonce)        ┌──────────────────────────────┐
│  Admin browser   │ ───────────────────────────────► │  Controller WP site          │
│  (manage_options)│                                  │  git-remote-updater          │
└──────────────────┘                                  │                              │
                                                      │  Settings::update_settings   │
                                                      │  Updater::update             │
                                                      │  Site_List_Table::delete     │
                                                      │      │                       │
                                                      │      │ site option:          │
                                                      │      │ {site, api_key}       │
                                                      │      ▼                       │
                                                      │  Webhooks::get_site_data     │
                                                      │   GET /namespace?key=…       │
                                                      │   GET /repos?key=…           │
                                                      │      │ (remote JSON)         │
                                                      │      ▼                       │
                                                      │  Webhooks::get_endpoint      │
                                                      │   base = restful_start ◄─────┼── remote-controlled
                                                      └──────────────┬───────────────┘
                                                                     │ wp_remote_get (no key added)
                                                                     ▼
                                              ┌──────────────────────────────────────┐
                                              │ Remote WP site running Git Updater   │
                                              │ REST webhook handler                 │
                                              │  → git fetch/checkout/…  ◄── OUT OF  │
                                              │  → download/unzip/overwrite  SCOPE    │
                                              └──────────────────────────────────────┘
```

**Trust boundaries:**

- **Admin browser → controller.** A logged-in user with the menu capability, plus
  a valid nonce. The code relies on the menu capability and nonce; it does not
  re-check capabilities in handlers (GW-1).
- **Controller → remote site.** The remote is *trusted* to return truthful
  `namespace`, `restful_start`, `site`, and repo metadata. All of it is used to
  build outbound requests and admin-visible HTML (GW-2, GW-3, GW-6).
- **Controller → git host.** Not touched here; the target's Git Updater handles it.
- **Secrets.** One secret exists: the target's Git Updater REST API key. It is
  stored plainly and transmitted as a query parameter (GW-4).

### Threat model

| Actor | Capability assumed |
|---|---|
| Unauthenticated visitor | Cannot reach any handler (no `nopriv` hooks, no public routes). |
| Authenticated low-privilege user | Can load `wp-admin` (so `admin_init` fires). Cannot view the plugin page. Could act **only** with a valid nonce obtained elsewhere. |
| `manage_options` admin | Full intended use. Also the actor most exposed to remote-supplied HTML and SSRF. |
| Network admin (multisite) | Same, with `manage_network_options`; config is network-wide. |
| Malicious / compromised configured remote | Controls the `/namespace` and `/repos` responses, therefore `restful_start`, `namespace`, `site`, `slug`, `type`, `branch`, `tag`, and response messages. |
| Network attacker on an `http://` configured site | Reads and can rewrite the API key and responses (no TLS). |
| Compromised git host | Out of scope; trusted absolutely by the target's Git Updater. |

**Assets:** the plaintext REST API keys; the controller admin session; the ability
to force updates across the fleet; the controller's outbound network reachability;
the integrity of the admin UI (phishing HTML).

---

## 3. Scope, method and limitations

- **In scope:** `git-remote-updater.php`, `src/Git_Remote_Updater/*.php`,
  `js/git-remote-updater-switcher.js`, `css/`, `composer.json`, `composer.lock`,
  `.github/*`, `readme.txt`.
- **Not audited:** the Git Updater plugin that performs installs (`Fragen\Git_Updater`),
  WordPress core, the git hosts, and the targets' server configuration.
- **Technique:** line-by-line review of every entry point and data flow; grep for
  dangerous sinks (`exec`, `shell_exec`, `proc_open`, `unserialize`, `eval`,
  `$wpdb`, `include`/`require` of dynamic paths, `ZipArchive`, `download_url`,
  `sslverify`, `current_user_can`); offline PoCs.
- **Limitations:** no live WordPress/multisite instance was exercised; the harness
  stubs WordPress APIs and records HTTP calls instead of performing them; KSES was
  not reimplemented, so GW-6 is documented from code rather than PoC'd; payload
  shapes in PoCs are synthetic but match what the code consumes. See Appendix D.

---

## 4. Findings

### GW-1 — State-changing handlers authorize on nonces alone

**Severity:** Medium · **CWE-862 (Missing Authorization)**

**Status:** Fixed — `current_user_can()` is now enforced (multisite-aware) in all
three write handlers and the page callback, gated on request intent.

**Locations**

- `Updater::update()` — `Updater.php:32-34`, hooked on `admin_init` (`Settings.php:34`).
- `Settings::update_settings()` — `Settings.php:114-120`, hooked on `admin_init`
  and `network_admin_edit_git-remote-updater` (`Settings.php:35-36`).
- `Site_List_Table::process_bulk_action()` — `Site_List_Table.php:222-227`, invoked
  from `prepare_items()` (`:290`) during page render.
- The only capability gate is menu registration: `Settings.php:43` chooses
  `manage_options` / `manage_network_options`, passed to `add_menu_page()` (`:53`)
  and `add_submenu_page()` (`:63`, `:72`).
- `current_user_can()` does not appear anywhere in the repository (verified: zero
  matches outside `vendor/`).

**Description.** All three handlers verify a nonce and then perform a privileged
action. None re-checks the capability. Nonces in WordPress bind an action to a
user session and a time window; they are **not** an authorization check. Because
`update_settings()` is attached to `admin_init` and `exit()`s after handling
(`redirect()` → `exit()`), it processes the request **before** the core Settings
API handler in `wp-admin/options.php` can enforce its own capability check.

**Preconditions.** A valid nonce. In normal use nonces are only printed on the
capability-gated screens, so a low-privilege user cannot mint one. Exploitation
therefore requires nonce disclosure — e.g. an XSS in another plugin, nonce reuse,
log/referer leakage, or another component minting the same action name. This is a
defense-in-depth failure, not an unauthenticated bypass.

**Impact.** With a leaked nonce: add an attacker-controlled "site" and key,
delete configured sites, or force `override=true` updates on every configured
target. The controller then sends its stored API key to the attacker-chosen value
of `site` (see GW-2/GW-3 for the remote-controlled variant).

**Evidence.** `sr01_nonce_only_authz` deletes a site with a valid nonce while
`$GLOBALS['poc']['user_can'] === false` and records **zero** capability checks.
`sr02_restful_start_ssrf` shows the update handler firing with the same conditions.

**Remediation.** Add an explicit capability check before the nonce check in each
handler, mirroring the menu logic:

```php
$capability = is_multisite() ? 'manage_network_options' : 'manage_options';
if ( ! current_user_can( $capability ) ) {
    wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'git-remote-updater' ), 403 );
}
```

Also add the same check at the top of `create_admin_page()` and
`process_bulk_action()` for defense in depth, and standardize the nonce-failure
behavior (GW-9).

---

### GW-2 — Remote-supplied `restful_start` controls a controller-side request (SSRF)

**Severity:** Medium (High when the controller runs on an internal network or cloud instance) · **CWE-918 (Server-Side Request Forgery)**

**Status:** Fixed — endpoints are rebuilt on the configured site's HTTPS
scheme/host/port, preserving only the remote path/query, and redirects are not
followed (`redirection => 0`) so a compromised host cannot bounce the request to
another host. `wp_safe_remote_get()` was intentionally not used; see the residual
note below.

**Locations.** `Webhooks::get_endpoint()` — `Webhooks.php:246-259`, specifically
`add_query_arg( $repo->type, $repo->slug, "{$site->restful_start}" )` at `:247`;
`Updater::update()` issues the request at `Updater.php:56`.

**Description.** The `/repos` response is trusted to supply `restful_start`, which
becomes the **base URL** of the webhook. Nothing validates its scheme or host
against the configured site. A compromised or malicious configured remote (or a
MITM on an `http://` remote) can return `http://169.254.169.254/…`, `http://127.0.0.1:…`,
or any internal address. When an admin clicks **Update**, the controller performs a
server-side GET to that URL, parses the body as JSON, and renders messages back to
the admin.

**Preconditions.** Attacker controls one configured remote's response, and the
admin triggers an update. Plain `wp_remote_get()` is used (not
`wp_safe_remote_get()`), so private/loopback destinations are not blocked; redirects
follow WordPress defaults (up to 5). The README explicitly recommends running the
controller from a **local development** install (`readme.txt:30`), which typically
sits inside a trusted network.

**Impact.** Controller-side request forgery: probing/actuating internal services,
cloud metadata endpoints, or localhost-only admin interfaces; the response is
partially reflected to the admin as feedback. No credential is attached to the
webhook by this plugin, so this is SSRF, not key exfiltration.

**Evidence.** `sr02_restful_start_ssrf` seeds a cached payload with
`restful_start = http://169.254.169.254/latest/meta-data` and records the
resulting `wp_remote_get()` URL.

**Remediation.** Derive the endpoint host from the configured site, not the remote
payload:

```php
$base = wp_parse_url( $site->restful_start );
$allowed = wp_parse_url( $site->site ); // configured host
if ( empty( $base['host'] ) || strcasecmp( $base['host'], $allowed['host'] ) !== 0 ) {
    return ''; // or rebuild from the configured host + known route
}
```

Reject non-`http(s)` schemes and require HTTPS. The fix rebuilds each webhook on
the configured host (dropping the remote scheme/host/port), which removes
cross-host SSRF. `wp_safe_remote_get()` was not adopted because the plugin
intentionally targets admin-configured, often local/internal sites — an accepted
residual (a privileged admin configuring an internal host is trusted config).

---

### GW-3 — Remote `namespace` injected into the credentialed request path

**Severity:** Low–Medium · **CWE-20 (Improper Input Validation)**

**Status:** Fixed — remote namespaces are allowlist-validated and fall back to
`github-updater/v1`.

**Locations.** `Webhooks::get_namespace()` — `Webhooks.php:88-102` (key attached at
`:92`, request at `:93`); use at `Webhooks.php:134-138`.

**Description.** The namespace returned by the remote is adopted verbatim and
concatenated into `"{$namespace}/repos"`, then used as
`{host}/wp-json/{namespace}/repos` with `?key=<API_KEY>` appended. Characters such
as `../`, `?`, and `#` redirect the credentialed request to a different path or
query on the **same** configured host. This is not cross-host SSRF (the host is
fixed), but it lets a malicious remote steer where the key is sent and which route
receives it.

**Preconditions.** Attacker controls the configured remote's `/namespace` response.

**Impact.** The API key is transmitted to an attacker-chosen route on the
configured host; the plugin then consumes whatever JSON comes back, feeding GW-2.
Useful for log poisoning, hitting unrelated endpoints that log query strings, or
bypassing a reverse proxy that only protects the expected path.

**Evidence.** `sr03_namespace_injection` returns
`{"namespace":"../../evil?x="}` and records
`https://victim.example/wp-json/../../evil?x=/repos&key=secretkey`.

**Remediation.** Allowlist the namespace before use, e.g.
`preg_match( '#^[a-z0-9/_-]+$#i', $namespace )` with `..` rejected; otherwise fall
back to `github-updater/v1`. Do not interpolate remote strings into a URL path
without validation.

---

### GW-4 — REST API key handled as plaintext

**Severity:** Medium · **CWE-312 (Cleartext Storage), CWE-319 (Cleartext Transmission), CWE-598 (Sensitive Information in Query String)**

**Status:** Fixed in part — the key is masked in the UI, the API-key field is a
password input, and `http://` is rejected except for local/private hosts
(loopback, `.test`/`.local`/`.internal`/`.home.arpa`, RFC1918, and IPv6 ULA).
Plaintext storage and the `?key=` query parameter remain; header-based transport
is a joint follow-up with Git Updater. Cleartext on a hostile LAN is a documented
residual for the local-HTTP exception.

**Locations**

- Storage: `Settings.php:127,140` and `:155-162` (`update_site_option('git_remote_updater', …)`).
- Display: `Site_List_Table.php:78-87` returns `api_key` raw; `get_columns()` exposes
  a "REST API key" column (`:160-168`).
- Transmission: `Webhooks.php:92,138` (`?key=`).
- Transport: `sanitize_url()` at `Settings.php:126,157` accepts `http://`.

**Description.** The key is a bearer secret: anyone who has it can invoke the
target's remote-management endpoints, including forced updates. The plugin stores
it unencrypted in the `git_remote_updater` site option (on single-site installs this
maps to `wp_options`), renders it verbatim in the Settings table, sends it as a URL
query parameter on every discovery request (where it lands in target/proxy/access
logs), and permits plaintext HTTP if the admin enters an `http://` URL.

**Preconditions.** Read access to the options table, database backups, object
cache, admin screen, or request logs on either side; or network interception of an
`http://` remote.

**Impact.** Full remote-management capability on the target (the key is equivalent
to the `key` parameter the target expects), plus forced `override=true` updates.

**Evidence.** `sr07_plaintext_key` shows the key is stored and rendered as-is;
`sr03_namespace_injection` shows it in the request URL.

**Remediation.**

- Mask it in the list table (`••••` plus the last 4 characters) and never print it
  in full.
- Reject or warn on non-HTTPS site URLs; document that the key travels in the
  query string and should be treated as a bearer credential.
- Prefer an `Authorization` header for server-to-server calls — this requires a
  matching change in Git Updater, so treat it as a joint follow-up.
- Consider encrypting at rest with a key derived from salts; note this only raises
  the bar against casual DB readers and does not protect a fully compromised site.

---

### GW-5 — Repo-data transient never invalidated on configuration change

**Severity:** Low · **CWE-459 (Incomplete Cleanup)**

**Status:** Fixed — the repo-data transient is deleted on every option write
(add and delete).

**Locations.** `Webhooks::get_site_data()` — `Webhooks.php:127-191` (read `:128`,
write `:178`); config writers `Settings.php:114-147` and
`Site_List_Table.php:222-243`.

**Description.** The `/repos` payload is cached in
`git_remote_updater_repo_data` for 600 seconds by default (filterable). Adding or
deleting a site does not delete or version the transient. Deleted sites keep their
cached repo list and endpoints until expiry; newly added sites are invisible until
expiry. Because the cached payload can include a key-bearing `restful_start`
(GW-2), stale secrets also linger.

**Preconditions.** None beyond normal admin use.

**Impact.** Stale endpoints/repo lists are used after configuration changes;
removed sites can still be triggered from the Update page until the cache expires.

**Evidence.** `sr08_stale_transient` performs a delete and an add and records no
`delete_site_transient()` call, with the transient still present.

**Remediation.** Call `delete_site_transient( 'git_remote_updater_repo_data' )`
whenever the option is written from either handler (or hook the option update),
and/or include a hash of the configured sites in the transient key.

---

### GW-6 — Remote-controlled markup rendered via `wp_kses_post`

**Severity:** Low · **CWE-79 (Cross-Site Scripting — mitigated, phishing-grade HTML)**

**Status:** Fixed — remote-derived messages and labels are rendered with
`esc_html()`.

**Locations.** `Actions::show_feedback()` — `Actions.php:59-73`, echo at `:67`;
`Webhooks::get_site_data()` error notice — `Webhooks.php:180-187`, echo at `:184`;
`Settings_Row::add_site_rows()` / `add_repo_rows()` — `Settings_Row.php:103,148`;
`Updater::parse_response()` — `Updater.php:95`.

**Description.** Remote response messages (`data.messages`, `error`), and the
`site` labels derived from remote JSON, are rendered to administrators through
`wp_kses_post()`. KSES strips scripts, but it permits a broad tag set including
links and formatting. A compromised remote can therefore place misleading links or
formatted text inside the controller's admin UI. `parse_response()` also
interpolates the parsed host and repo name into a `<strong>` string without
escaping them first.

**Preconditions.** Attacker controls a configured remote's response messages or
`site` fields.

**Impact.** Admin-visible HTML injection (phishing/UI spoofing), not script
execution. Severity is limited by KSES and by the fact that only capability-gated
admins see it.

**Evidence.** Not PoC'd: faithfully reproducing KSES is out of proportion for a
Low finding. The rendering sinks are cited above.

**Remediation.** Use `esc_html()` for values that are expected to be plain text
(hosts, status strings, `{$site}: {$repo}` headers). Keep `wp_kses_post()` only
where markup is genuinely expected, or narrow it with `wp_kses()` and an explicit
allowlist.

---

### GW-7 — Unbounded retry loop on transport errors

**Severity:** Low · **CWE-835 (Loop with Unreachable Exit Condition), CWE-400 (Uncontrolled Resource Consumption)**

**Status:** Fixed — retries are bounded (default 3, filterable via
`git_remote_updater_webhook_attempts`, clamped 1–5) and the response is parsed
once per webhook.

**Location.** `Updater::update()` — `Updater.php:55-58`.

**Description.** For each webhook, a `do { … } while ( is_wp_error( $response ) )`
loop retries indefinitely, 10 seconds per attempt, appending a feedback entry each
iteration. A permanently unreachable or black-holed destination hangs the admin
request and grows memory/`$message` without bound. The README documents the intent
("continue to attempt updating until it succeeds") but there is no cap, backoff, or
total-time budget.

**Preconditions.** Admin triggers an update at a destination that keeps returning
a `WP_Error` (connection refused, DNS failure, TLS failure, timeout).

**Impact.** Self-inflicted denial of service (stuck PHP-FPM/Apache worker, memory
growth) against the controller; no remote attacker required.

**Evidence.** `sr05_unbounded_retry` aborts the harness itself after 40 retries and
reports 40 recorded requests.

**Remediation.** Cap attempts (for example 3) or impose a total time budget;
add a short backoff; stop retrying non-transient errors; keep the feedback array
bounded.

---

### GW-8 — No output encoding in list-table columns

**Severity:** Low (informational until an alternate write path exists) · **CWE-79 (potential)**

**Status:** Fixed — columns encode their values, the `print_r()` dump is removed,
and the key column is masked.

**Locations.** `Site_List_Table::column_default()` — `:78-87` (raw `site`/`api_key`
return at `:81-82`, `print_r($item)` fallback at `:85`); `column_site()` —
`:104-126` (raw `$item['site']` and `$item['ID']` in `sprintf` at `:112-122`);
`column_cb()` — `:137-145` (raw `$item['ID']`; the `cb` column is currently
disabled in `get_columns()` at `:160-168`).

**Description.** `WP_List_Table` echoes column return values directly. These
columns do not encode their values. On the normal write path the stored values have
been sanitized (`sanitize_url`, `sanitize_key`/`sanitize_text_field`), which strips
tags and quotes, so no direct stored XSS was found. But output encoding is the
defense in depth that survives a future or alternate write path (option import,
filter, direct DB write, a new field).

**Preconditions.** A write path that stores markup without the current sanitizers.

**Impact.** Potential admin-side stored XSS if the ingress invariant is ever
broken.

**Evidence.** `sr06_unescaped_output` shows both column methods returning raw
`<img src=x onerror=alert(1)>`.

**Remediation.** `esc_html()` the site and API key, `esc_url()` the delete link,
`esc_attr()` the ID, and escape or remove the `print_r()` fallback.

---

### GW-9 — Type-juggling and inconsistent failure modes in admin handlers

**Severity:** Low · **CWE-20 (Improper Input Validation)**

**Status:** Fixed — inputs are type-checked, deletion is POST-only with a
verified nonce, sort inputs are allowlisted, nonce failures are standardized via
`wp_die()`, and the loose `switch` was replaced with `if`/`else`.

**Locations and issues**

- `Updater.php:39` — `array_search( 'Update', $_POST, true )` is run on raw POST;
  `false`/`""` flows into `strpos()`/`str_replace()` and undefined-index lookups
  (`:44-49`), producing warnings when no button matched.
- `Settings.php:126,157` — `sanitize_url()`/`trim()` receive a possibly array-shaped
  value; on PHP 8 this raises a `TypeError` inside an `admin_init` handler.
- `Settings.php:123,200` — raw `$_POST['option_page']` / `$_GET['page']` comparisons
  (strict against a constant, so safe in practice, but unslashed/unsanitized).
- `Site_List_Table.php:229` — a destructive action reads `$_REQUEST` (GET + POST +
  **cookies**) and is reachable via a GET link (`:112`), so crawler/prefetch or a
  leaked link can trigger deletion if the nonce is present.
- `Site_List_Table.php:371-375` — `orderby` is used unchecked as an array key
  (warnings only; no SQL).
- `Site_List_Table.php:396` — a `process-items` nonce is printed but never verified
  (dead/misleading control).
- Nonce failures are inconsistent: `check_admin_referer()` dies (`Updater.php:33`)
  while `wp_verify_nonce()` paths return silently (`Settings.php:118`,
  `Site_List_Table.php:224-226`).

**Preconditions.** Valid nonce for the `TypeError` path (admin self-DoS); no nonce
needed for the warning paths.

**Impact.** PHP warnings/notices that can leak paths in debug logs; a fatal
`TypeError` breaks the request; destructive GET semantics; audit confusion from a
dead nonce.

**Evidence.** `sr10_array_typeerror` raises `TypeError` from
`Settings::update_settings()` with an array-shaped `git_remote_updater_site`.

**Remediation.** `wp_unslash()` and type-check before sanitizing
(`is_string()`/`is_scalar()`); use `$_POST` (not `$_REQUEST`) and POST-only for
destructive actions; use `sanitize_key()` on POST values; remove or verify the dead
nonce; standardize nonce failures to `wp_die()`.

---

### GW-10 — Dead `list_directory()` glob helper

**Severity:** Info · **CWE-20 (latent)**

**Status:** Fixed — method deleted.

**Location.** `Webhooks.php:111-119`.

**Description.** `list_directory()` runs `glob( "{$dir}/*.json" )` and has **no
callers** (verified). If revived with a tainted directory, it becomes a
glob-pattern injection primitive. It is also a reminder of the removed
JSON-storage design.

**Remediation.** Delete the method.

---

### GW-11 — Release workflow action pinning

**Severity:** Info–Low · **CWE-1357 (Reliance on Insufficiently Trustworthy Component)**

**Locations.** `.github/workflows/releases.yml`,
`.github/workflows/generate-pot-pr.yml`, `.github/FUNDING.yml`; `composer.json`,
`composer.lock`.

**Status.** Fixed. The workflows were moved from `.github/*.yml` to
`.github/workflows/*.yml`, and every `uses:` is pinned to a commit SHA with a
version comment; Dependabot keeps the pins current. `FUNDING.yml` correctly
stays at `.github/`.

**Observations**

- Actions were previously loosely pinned (`actions/checkout@master` was a moving
  branch ref). All `uses:` entries are now full commit SHAs with version
  comments, and `.github/dependabot.yml` proposes updates.
- Build provenance is generated on tag push, but **nothing in this plugin's update
  path verifies attestations** — Git Updater installs the tag archive. Provenance
  is only meaningful if a consumer checks it.
- Supply-chain surface is otherwise small: the only production requirement is
  `php >= 7.2`; WPCS is a dev dependency.

**Remediation.** Done — actions are SHA-pinned and Dependabot is enabled. Document
that attestations are advisory unless a verifier is added.

---

## 5. Additional observations

- **Discovery egress on page view.** `Settings_Row::__construct()` calls
  `init()` (`Settings_Row.php:32-36`), so merely rendering the **Update** page can
  issue outbound `/namespace` and `/repos` requests to every configured site on a
  cache miss (`Webhooks.php:127-191`). This is by design but worth documenting:
  it sends the API key and reveals the controller's IP to every configured target.
- **Documentation mismatch.** `readme.txt` states feedback is written to
  `debug.log`, but there is no `error_log()`/logging call in `src/`. The claim
  likely refers to WordPress's HTTP API logging or the target side. Fix the docs
  or add logging deliberately (and never log key-bearing URLs).
- **`can_run()` kills the page.** `Settings_Row::can_run()` `wp_die()`s when no
  site/repo config exists (`Settings_Row.php:41-46`). This is availability/UX, not
  security, but it makes an unconfigured Update page a dead end.
- **Escaping misuse.** `Settings.php:100` uses `esc_attr__( $action )` (a
  translation function) on a dynamic, non-translatable action string. Use
  `esc_attr()`.
- **Composer mapping.** `composer.json:37` maps `Fragen\Git_Updater\` to
  `src/Git_Updater`, which does not exist in this repository. `Icons` only resolves
  when the sister plugin's autoloader is active; the code correctly guards with
  `class_exists()` and falls back to Dashicons. Not a vulnerability, but a runtime
  coupling to document.
- **Multisite storage.** The option uses `*_site_option()` (network-wide), which is
  correct for a `Network: true` plugin. Ensure the GW-1 fix checks
  `manage_network_options` in that context.

---

## 6. Verified positive controls

These were confirmed and should be preserved:

- **No shell/git/filesystem surface.** No `exec`, `shell_exec`, `passthru`,
  `proc_open`, `popen`, `system`, backticks, `WP_Filesystem`, `unzip_file`,
  `ZipArchive`, or git invocation anywhere in the repository. This plugin cannot
  execute commands.
- **No unauthenticated entry points.** No `wp_ajax_nopriv_*`, `admin_post_nopriv_*`,
  `register_rest_route`, `wp_schedule_event`, shortcodes, block registration,
  uploads, or direct `$wpdb` queries.
- **Nonces are present on every write path** (`check_admin_referer` for updates;
  `wp_verify_nonce` for settings and deletion). GW-1 is about *adding* capability
  checks, not about missing nonces.
- **Button-target selection is an allowlist lookup.** `Updater::update()` uses the
  POST button name only as an array key into pre-built URL lists
  (`Updater.php:39-51`); it is never concatenated into a URL or command.
- **URL arguments are encoded.** `add_query_arg()` URL-encodes `type`, `slug`,
  `branch`, and `tag`; the SSRF risk is the *base* URL, not argument injection.
- **Redirect is host-pinned.** `Settings::redirect()` builds a URL on a fixed
  `admin_url()`/`network_admin_url()` base and uses `wp_safe_redirect()`
  (`Settings.php:182-191`); practical open redirect was not found.
- **No TLS downgrade in code.** No `sslverify => false` or equivalent; HTTPS
  requests use WordPress's default certificate verification.
- **JS is inert.** `js/git-remote-updater-switcher.js` only shows/hides table
  sections. No AJAX, no nonce handling, no `innerHTML`, no `wp_localize_script`
  data exposure.
- **Assets are admin-only and page-scoped** (`Settings.php:198-214`).
- **Normal write path sanitizes input** (`sanitize_url`, `sanitize_key`,
  `sanitize_text_field`) and stores into a dedicated site option.

---

## 7. PoC harness

The harness lives in `tests/security/` and is offline and deterministic. Each
scenario runs in its own PHP process because the handlers end in `exit()`;
evidence is captured by a shutdown handler.

```sh
php tests/security/run-pocs.php
php tests/security/run-pocs.php --verbose
```

Current result: **14/14 regression checks pass**. These replay the original
attacks and assert the fixed behaviour; the pre-fix renderings are preserved in
the harness git history. See `tests/security/README.md` for the layout and
scenario map.

Post-fix output highlights:

```
sr02  webhook stayed on the configured host:
      https://victim.example/latest/meta-data?plugin=demo&branch=main&override=1
sr03  hostile namespace fell back to github-updater/v1:
      https://victim.example/wp-json/github-updater/v1/repos?key=secretkey
sr04  hostile branch ref produced no webhook (skipped)
sr05  failing webhook retried exactly 3 times, then gave up
sr11  local HTTP site saved; public HTTP site rejected
sr12  local endpoint kept http://127.0.0.1:8080
```

---

## 8. Sister-plugin boundary checklist (Git Updater)

This repository cannot execute git, so the references to git-injection risk below
are **out of scope here** and must be verified in the Git Updater plugin. When that
audit happens, cover:

1. **Webhook authentication.** How the `key` query parameter is validated; whether
   header auth is supported; replay/rate limiting; whether permission callbacks
   are used for REST routes.
2. **Command construction.** `proc_open()` array form vs. shell string;
   `escapeshellarg()`/`escapeshellcmd()`; rejection of leading-dash refs and
   `--`-prefixed arguments; rejection of `-c`, `--upload-pack`, `--config`,
   `ext::`, `file://`, and attacker-controlled `ssh://` hosts.
3. **Ref validation.** `branch`/`tag` should match
   `^[A-Za-z0-9._/-]+$`, reject leading `-`, `..`, whitespace, and control
   characters; prefer `git check-ref-format`.
4. **Git hardening.** `protocol.allow=never` (or an explicit allowlist),
   `protocol.ext.allow=never`, submodule policy, and environment isolation.
5. **Download and extraction.** Host allowlist for `download_url`, Zip Slip
   (`../` in entry names), symlink handling, file permissions, and atomic
   move/overwrite of plugin/theme directories.
6. **Update trust.** Integrity of `pre_set_site_transient_update_*` data, version
   comparison, and rollback/backup behavior.
7. **Token handling.** How GitHub/GitLab tokens are stored, scoped, and logged;
   whether any secret can appear in a URL or error message.
8. **`restful_start` contents.** Capture a real `/repos` payload (Appendix C) and
   confirm whether `restful_start` embeds the API key. If it does, the key is
   persisted in the controller's transient and stored option, and appears in the
   target's request logs.
9. **Logging.** Whether key-bearing URLs are written to `debug.log` or any
   monitoring system.

**Defense in depth on this side:** validate `slug`, `type`, `branch`, and `tag`
against allowlists before building webhook URLs, so a malicious remote cannot use
this plugin to hand hostile refs to the target (GW-2/GW-3 mitigations).

---

## 9. Remediation roadmap

**P1 — do first**

- **GW-1:** explicit `current_user_can()` checks in `Updater::update()`,
  `Settings::update_settings()`, `Site_List_Table::process_bulk_action()`
  (multisite-aware), plus defense-in-depth in `create_admin_page()`.
- **GW-2:** pin `restful_start` to the configured host/scheme; use
  `wp_safe_remote_get()`; reject non-HTTP(S).
- **GW-4:** mask the key in the UI; reject or warn on `http://`; document the
  bearer-secret model; plan header-based auth with Git Updater.

**P2 — hardening**

- **GW-3:** allowlist the remote namespace.
- **GW-5:** invalidate the repo transient on add/delete/option change.
- **GW-7:** cap retries and total time; back off.
- **GW-8:** output-encode the list-table columns.

**P3 — cleanup and process**

- **GW-9:** input type checks, POST-only destructive actions, remove dead nonce,
  standardize nonce failures.
- **GW-6:** `esc_html()` for plain-text fields; narrow KSES.
- **GW-10:** delete `list_directory()`.
- **GW-11:** pin action SHAs, fix docs (workflows are now under `.github/workflows/`).
- **Docs:** correct the `debug.log` claim; document discovery egress and the
  `http://` caveat.

---

## Appendix A — Harness usage

```sh
php tests/security/run-pocs.php            # exit 0 = all findings reproduced
php tests/security/run-pocs.php --verbose  # dump state on failure
```

- `wp-stubs.php` defines `WPINC`, stubs the WordPress APIs the handlers use, and
  records state in `$GLOBALS['poc']`. `wp_remote_get()` records the URL and returns
  a queued response — no network access.
- `cases.php` drives the handlers; `expectations.php` asserts the evidence.
- `poc-case.php` runs one scenario in a child process; `run-pocs.php` orchestrates.
- The harness is excluded from `phpcs` by `phpcs.xml` (`/tests/*`) and passes
  `php -l`.

## Appendix B — Manual verification on a live WordPress install

Use a disposable test site. **These steps can modify data; do not run them on a
production controller.**

1. **Setup.** Install WordPress, activate Git Updater and Git Remote Updater, and
   add one test site (HTTPS) on the plugin's Settings page.
2. **GW-1 (nonce vs. capability).** As an admin, open the Settings page and copy a
   nonce from the form HTML. In a separate browser logged in as a Subscriber, replay
   a settings POST or the delete action carrying that nonce. Expected: a 403
   "Sorry, you are not allowed to do that." and no write.
3. **GW-2 (SSRF).** Point the test site at a server you control that returns a
   `/repos` payload with `restful_start` set to `http://127.0.0.1:<port>/probe`.
   Click **Update**. Expected: the request goes to the configured HTTPS host, and
   the controlled server receives no callback.
4. **GW-3 (namespace).** Return `{"namespace":"../../evil"}` from `/namespace`.
   Expected: the next request uses `/wp-json/github-updater/v1/repos`, with no
   `../` in the path.
5. **GW-7 (retry).** Point a webhook at a closed port and submit an update.
   Expected: exactly three attempts (by default), then feedback; the request
   returns instead of hanging.
6. **GW-5 (stale transient).** Add a site, load the Update page to populate the
   transient, then delete the site. Expected: the repo list updates immediately
   and the `git_remote_updater_repo_data` transient is gone.
7. **GW-4 (key exposure).** On the Settings page, confirm the API key column shows
   only a masked suffix and the input is `type="password"`. `http://example.com`
   is rejected with an error notice, while `http://localhost:8080` is accepted.
   (The key remains plaintext in `wp_options`; that is the documented residual.)

## Appendix C — Capturing a real `/repos` payload

Resolve the open question about `restful_start` contents:

```sh
curl -s "https://TARGET/wp-json/git-updater/namespace?key=KEY"
curl -s "https://TARGET/wp-json/NAMESPACE/repos?key=KEY" | tee /tmp/repos.json
```

Redact secrets before sharing. Check:

- Which object carries `slugs`, `restful_start`, and `site`.
- Whether `restful_start` contains `key=` or any token.
- Whether `namespace` is attacker-influenced on the target.
- How error bodies look when the key is wrong (do they echo it?).

## Appendix D — Limitations

- Static review plus offline stubs; no live single-site/multisite run was performed.
- The sister Git Updater plugin was not audited; GW-4's downstream impact and the
  git-injection checklist are explicitly out of scope.
- KSES behavior (GW-6) is described from the code and WordPress semantics, not
  reproduced in the harness.
- PoC payloads are synthetic but match the shapes the code consumes; confirm with
  a real payload per Appendix C.
- No dynamic fuzzing or dependency-vulnerability scanning was performed; the
  production dependency surface is only `php >= 7.2`.

---

*Prepared as a point-in-time review of the `develop` branch. Re-test after the P1
changes, since the GW-1 fix alters authorization behavior across all three
handlers.*
