<img src="public_html/assets/logo.svg" alt="MemoryDown" width="96" height="96">

# MemoryDown

A tiny personal AI memory server in plain PHP. It gives ChatGPT and other MCP
clients persistent memory, stored as **Markdown files**, over MCP with OAuth 2.1.
Designed for cheap PHP shared hosting: no VPS, no Docker, no Node, no database
requirement, no long-running processes. FTP-deployable.

One instance serves several people: every account has its own memory, its own
username and password, and its own API tokens — the same credential opens the
admin UI and the MCP consent page.

> **Disclaimer:** This project was vibe-coded with AI assistance. It works for
> its author's personal use case.

```
ChatGPT / OpenCode / other MCP clients → MCP over HTTPS → OAuth 2.1 → MemoryDown → Markdown files (one directory per account)
```

## Features

- **Markdown is the source of truth.** Each memory is a `.md` file with simple
  frontmatter, portable to Obsidian / VS Code / any editor.
- **Accounts.** Every account gets its own directory (`data/users/<username>/`),
  its own password and its own API tokens. There is no query, no search and no
  file operation that can reach across that boundary, and admins manage the
  accounts at `/ui/users`.
- **One password per person**, used for both the admin UI and the OAuth consent
  page. Changing it invalidates that account's other sessions and MCP tokens
  immediately.
- **MCP over Streamable HTTP**, serving both the `initialize` handshake
  (through `2025-11-25`) and the stateless `2026-07-28` revision.
- **OAuth 2.1** authorization-code + PKCE (S256), refresh-token rotation with
  reuse detection (replaying a rotated token revokes its whole family),
  RFC 7009 revocation, RFC 9207 issuer identification, dynamic client
  registration (DCR), RFC 9728 protected-resource metadata and RFC 8414
  authorization-server metadata. One authorization server serves the whole
  instance; *which* account a connection reaches is decided on the consent
  page.
- **Seven MCP tools:** `remember`, `recall`, `search_memory`, `read_memory`,
  `update_memory`, `forget_memory`, `list_memory`. All categories except
  `writings` are read **and** write; `writings` is read-only through MCP.
- **Admin UI** at `/ui`: a two-pane browser/editor (search on the left,
  Markdown editor + live preview on the right) protected by a username and
  password. Themes, autosave, drag-to-move between categories. An
  **All / Active / Archived** filter, a per-memory **Archived** checkbox, and
  `tag:foo` search.
- **Settings** at `/ui/settings` (your own password and API tokens) and
  **Users** at `/ui/users` (admins only: create, disable, reset, promote, delete).
- **Search:** a disposable SQLite FTS5 index (BM25) per account, rebuilt from the
  Markdown on demand, with automatic fallback to a direct file scan. Archived
  memories stay indexed and searchable but rank after active ones. Matching
  ignores diacritics, so `posta` finds `pošta` either way, and results are
  ordered by match then by recency.
- **Read-only public writings API** at `/public/writings`: publish entries in the
  `writings` category (`public: true`) as Markdown over a token-gated GET API, for
  a personal website to consume. Disabled by default; the token is per account.
- **Read-only workflows API** at `/api/workflows`: the same idea for the
  `workflows` category, so a runner (or any tool) can read the definitions and
  their authorisation state over HTTP instead of the filesystem. Token-gated,
  disabled by default, and there is nothing to write with.
- **Workflow definitions** in `workflows`: a Markdown entry tagged `executable`
  is a definition a runner may execute, with its instructions in natural
  language and its configuration (`mode`, `schedule`, `timezone`,
  `allowed_tools`, `run_if`, `mail_context`, `mailbox`, `mail_account`, `mail_mark_read`,
  `llm_provider`, `llm_model`, `llm_temperature`) in a small YAML block in the body.
  The tag can only be added in the admin UI, and any entry carrying it is
  read-only through MCP — an agent can propose a workflow, never authorise or
  rewrite one. The most permissive mode, `yolo`, runs the allowlist without
  asking, and the runner honours it only when its own instance-wide switch is on.
  See [`docs/WORKFLOWS.md`](docs/WORKFLOWS.md).
- **Deletes are recoverable:** anything deleted — in the UI or by an agent — goes
  to a `.trash/` folder instead of vanishing, and can be restored until you empty
  it. Deleting an *account* moves its whole directory aside the same way.
- **Private entries:** any memory can be marked **Private** in the editor — hidden
  from every AI-facing reader (all MCP tools on both connectors, the writings API,
  the workflows API) while staying a normal Markdown file in your own UI, backup
  and Obsidian. Only you can set or lift it; agents cannot see such an entry, not
  even by id. Search it in the UI with `is:private`.
- **One-click backup** at `/ui/backup`: every Markdown file of one account as a
  zip, with no credentials in it; an admin can download any account's.
- **Diagnostics** at `/health`, `/health/mcp`, `/health/oauth`, with a human
  page of links at `/about` (the site root itself opens the admin UI).
- **Filesystem-safe:** strict path whitelisting prevents traversal.
- **An admin connector** at `/mcp/all` for administrators: the same seven tools,
  over every enabled account at once, with an `owner` argument on each. It is a
  separate OAuth audience, so an ordinary connector's token cannot reach it, and
  the ordinary `/mcp` connector offers no `owner` at all. See
  [The admin connector](#the-admin-connector).

## Requirements

- **PHP 8.2+** (`composer.lock` is pinned to stay installable on 8.2/8.3/8.4;
  regenerate with a matching PHP if you target another version).
- Extensions: `fileinfo`, `mbstring`, `openssl` (`curl` recommended).
  Optional but recommended: `pdo_sqlite` (with FTS5) for the fast search index.
- Composer, used locally before uploading.

## Install

### Run locally

```bash
composer install
php -S 127.0.0.1:8080 -t public_html public_html/index.php
```

Open http://127.0.0.1:8080/health.

### Deploy (shared hosting, FTP)

1. `composer install --no-dev --optimize-autoloader` locally.
2. Upload the project via FTP (including `vendor/`).
3. Point the domain/subdomain **document root at `public_html/`**.
4. Make `data/` writable by PHP (`data/users`, `data/auth`, `data/sessions`,
   `data/logs` are created/used there; each account's memory and index go inside
   `data/users/<username>/`).
5. Copy `.env.example` to `.env`, fill it in, and upload it (see Configuration).
6. Open `https://your-domain/health` and confirm `{"status":"ok",...}`.
7. Open the domain root: it redirects to `/ui` and shows the one-time setup
   (see Admin UI). Diagnostics are at `/health`; `/about` lists the endpoints.
8. Connect ChatGPT (see below), signing in on the consent page as that account.

If you cannot change the document root, the root `.htaccess` denies everything
except `public_html/`; point the domain at the project root instead.

> **Composer + PHP version.** Run Composer with a PHP that matches the target
> host. On a machine with an older default `php`, call a newer binary explicitly
> (e.g. `php8.4 /path/to/composer.phar install ...`). To build for a host on
> 8.3: `composer config platform.php 8.3.0 && composer update --no-dev`.

### Upgrading an existing install

Back up `data/` and `.env`, then upload the new files. **Never overwrite
`data/` or `.env`** — they hold your memories, accounts, OAuth tokens and secrets
(deleting `data/auth/` forces every MCP client to re-authenticate). Run
`composer install --no-dev --optimize-autoloader` if dependencies changed. To
roll back, restore the previous code files; `data/` and `.env` are untouched.
What changed between versions is tracked in [`CHANGELOG.md`](CHANGELOG.md).

<details>
<summary>Upgrading from a version without accounts</summary>

The first request after the upgrade migrates a single-user instance to accounts,
once, with no manual step:

1. It creates the first **admin** account from what the old configuration had:
   the username from `OAUTH_USERNAME` (or `admin`), and the password from
   `ADMIN_PASSWORD_HASH`, else the hash an older version stored in
   `data/auth/ui.json`, else `OAUTH_CONSENT_PASSWORD`. Where the admin UI password
   and the consent password differed, the **admin UI password wins** — that is
   the one the instance owner knows, and consolidating onto one password per
   person is the point of the change. The other one stops working.
2. It moves the corpus: every category directory and the `.trash` of
   `MEMORY_PATH` (default `data/memory`) becomes that admin's memory. Anything
   else at that root — the explanatory `README.md` — stays where it is.

From then on those environment variables are **ignored** (they were only seed
material), which is what makes changing a password in the UI stick: previously
`ADMIN_PASSWORD_HASH` overrode the stored hash forever.

Seeding happens once, recorded in `data/auth/migration.json`. If
`data/auth/users.json` is later deleted, the instance is *unowned* rather than
re-seeded from stale environment values — the way back in is `/ui/setup`, guarded
by `ADMIN_SETUP_TOKEN`.

After migrating you can delete `data/memory` (its corpus has moved) and
`data/index` (the index is per account now, and disposable), along with the
retired `MEMORY_PATH` / `INDEX_PATH` settings. Keep a copy until you are happy.
</details>

## Configuration

Read in order: **real environment → `.env` file → built-in defaults**. Values set
in the hosting panel or php.ini win over `.env`.

| Variable | Default | Purpose |
| --- | --- | --- |
| `APP_BASE_URL` | `http://127.0.0.1:8080` | Public HTTPS base URL, no trailing slash |
| `APP_ENV` | `development` | `production` / `development` |
| `DATA_PATH` | `./data` | Runtime data (accounts, auth, sessions, logs) |
| `USERS_PATH` | `./data/users` | Where each account's memory and index live |
| `LOG_PATH` | `./data/logs` | Request log directory |
| `MCP_SESSIONS_PATH` | `./data/sessions/mcp` | MCP transport sessions, one directory per account |
| `MEMORY_PATH` | `./data/memory` | **Deprecated, migration only**: the corpus of a pre-accounts instance, read once |
| `OAUTH_USERNAME` | *(empty)* | **Deprecated**: seed username for the first account |
| `OAUTH_CONSENT_PASSWORD` | *(empty)* | **Deprecated**: seed password for the first account |
| `OAUTH_CIMD_ALLOWED_ORIGINS` | `chatgpt.com,localhost,127.0.0.1,::1` | Origins accepted as a CIMD fallback |
| `OAUTH_ACCESS_TOKEN_TTL` | `3600` | Access token lifetime (seconds) |
| `OAUTH_REFRESH_TOKEN_TTL` | `7776000` | Refresh token lifetime (seconds) |
| `OAUTH_CODE_TTL` | `600` | Authorization code lifetime (seconds) |
| `UI_ENABLED` | `true` | Enable the admin UI at `/ui` |
| `APP_DEFAULT_LOCALE` | `sl` | Language of the admin UI when neither a cookie nor `Accept-Language` decides: `sl`, `en` or `it` |
| `ADMIN_PASSWORD_HASH` | *(empty)* | **Deprecated**: seed password hash for the first account; otherwise set the first one via `/ui/setup` |
| `ADMIN_SETUP_TOKEN` | *(empty)* | Optional extra secret for the first-run `/ui/setup` form (and the only way back into an instance whose account store was deleted) |
| `INDEX_ENABLED` | `true` | Build the SQLite FTS5 search index (one per account) |
| `PUBLIC_API_ENABLED` | `false` | Serve published writings read-only at `/public/writings` |
| `WORKFLOWS_API_ENABLED` | `false` | Serve the `workflows` category read-only at `/api/workflows` |
| `MCP_READ_TOKEN_ENABLED` | `false` | Accept each account's static read-only MCP token on `/mcp` and the base URL, for server-to-server MCP clients (read tools only) |
| `RATE_LIMIT_ENABLED` | `true` | Per-IP rate limiting on the OAuth token + consent endpoints and the admin sign-in + setup forms |
| `RATE_LIMIT_TOKEN_MAX` | `30` | Max token requests per IP per window |
| `RATE_LIMIT_CONSENT_MAX` | `10` | Max consent submissions per IP per window |
| `RATE_LIMIT_LOGIN_MAX` | `10` | Max admin sign-in submissions per IP per window |
| `RATE_LIMIT_SETUP_MAX` | `5` | Max first-run setup submissions per IP per window |
| `RATE_LIMIT_WINDOW` | `60` | Rate-limit window in seconds |
| `HSTS_ENABLED` | `false` | Send `Strict-Transport-Security` on every response (enable only on permanently-HTTPS deployments) |
| `LOG_MAX_BYTES` | `5242880` | Rotate `app.log` once it grows past this many bytes (one `.1` file kept) |

There is **no setting for accounts, passwords or API tokens**: they live in
`data/auth/users.json` and are managed in the admin UI, so a leaked copy of
`.env` is not a copy of everybody's credentials. `.env` decides how the instance
behaves, not who may use it.

```
APP_BASE_URL=https://memory.example.com
APP_ENV=production
```

## Admin UI (`/ui`)

An Obsidian-style web UI for browsing, searching and editing memories, separate
from the MCP/OAuth layer. Sign in with your **username and password** — the same
pair the MCP consent page asks for.

Opening the domain root brings you here: `/` is a redirect to `/ui`, so a plain
visit lands on the sign-in page (or on the one-time setup, or straight in the
editor if the session is already signed in). The endpoint list that used to live
at `/` is now at `/about`, linked from the bottom of the sign-in page. With
`UI_ENABLED=false` the root keeps showing that list instead, since there is no
UI to open.

- **Left pane:** live search above memories grouped by category, with an
  **All / Active / Archived** filter. Search accepts `tag:foo` to require a tag
  (e.g. `tag:project-x notes`). Archived memories stay searchable and are shown
  with an `archived` badge, ranked after active ones. A brand-new memory has no
  file yet, so it appears as a **provisional row** above the categories from the
  first unsaved change; it is replaced by the real row as soon as the entry is
  created.
- **Right pane:** title, category, tags, Markdown editor with a **Preview** tab
  (rendered server-side by `league/commonmark`, raw HTML escaped). The
  **Archived** checkbox archives/restores an entry (kept as frontmatter, never
  deleted). **Autosave** (on switching memories, on blur, and after ~20s idle);
  `Ctrl/Cmd+S` forces a save. A **tag chip**, **Archived** and **Public** save
  straight away rather than on the idle timer — toggling the reserved
  `executable` chip is what activates a workflow, and its verdict has to appear
  with the click. Drag a memory onto a category to move it. Themes
  (white/dark/retro/green/blue) are remembered in `localStorage`.
- **Delete** appears next to the title for existing memories. It moves the entry
  to the trash (see below) rather than destroying it.
- **The filename follows the title.** Renaming an entry and saving moves the
  `.md` file to a name built from the new title, keeping the six-hex suffix that
  identifies it (`stari-naslov-a1b2c3.md` → `novi-naslov-a1b2c3.md`), so the
  sidebar, the breadcrumb, `list_memory` and `/api/workflows` stop showing the
  old name. Saving after a rename uses the id the response returned, so editing
  carries on uninterrupted. Deliberate limits:
  - **MCP never renames.** `update_memory` keeps the id an agent was handed, so a
    later tool call cannot hit a file that no longer exists.
  - **A published writing keeps its id** while `public` is set: that id is the URL
    `/public/writings/{id}` serves, so a retitled post would break its own
    permalink. Unpublish it first if the filename really should change.
  - **Filenames this app did not generate are left alone** — a file dropped into
    the memory directory by hand (or restored by rsync) may be linked from
    Obsidian, so it is never renamed out from under that link. Only ids of the
    `{slug}-{6 hex}` shape are moved.
  - An empty title never renames anything (it would become `memory-xxxxxx.md`).
  - The suffix is kept, but the title part is not, so anything that stored the old
    id outside MemoryDown — a runner's `category/id`, a bookmark, a link inside
    another note — has to be updated after a rename.
- **Menu:** *Reindex*, *Backup* (download a zip of your memory), *Trash*
  (restore or purge deleted entries), *Settings*, and *Users* for admins, plus
  the theme picker and sign-out.

### First run

Open `/ui` on a fresh install: with no accounts it shows a one-time `/ui/setup`
page that creates the first **admin** account. Set `ADMIN_SETUP_TOKEN` beforehand
so a stranger cannot claim the instance, then remove it from `.env`.

An instance upgraded from a single-user version already has its admin (see
Upgrading) and goes straight to the login page.

### Settings (`/ui/settings`)

Your own password and your own API tokens, for anybody who is signed in:

- **Password.** This is also the password MCP clients use on the consent page.
  Changing it invalidates every other session and every OAuth token of that
  account and signs them out; you stay signed in where you changed it. The API
  tokens below keep working.
- **API tokens.** One per publishing API (`writings`, `workflows`), plus the
  read-only MCP token (`mcp_read`, see
  [Server-to-server clients](#server-to-server-clients-the-read-only-mcp-token)).
  Generate, rotate and clear them here, and read them back whenever you need to
  copy one somewhere. *Rotating* is immediate: whatever used the old token stops
  working.
- **Backup** of your own memory.

### Users (`/ui/users`, admins only)

Create an account (username, role and password; the username becomes that
person's data directory and cannot be changed later), promote or demote, disable,
reset a password, hand out an API token, and delete.

- **An admin sees the accounts and can download their memory. Nothing else.**
  There is no way to browse or edit another account's entries from the UI: the
  isolation the storage layout gives is not undone by a convenient button.
- **Disabling** an account stops it everywhere at once — sessions, OAuth tokens
  and API tokens. **Re-enabling does not revive the sessions and OAuth tokens**,
  because they are stamped with the account's credential epoch; the API tokens
  (including the read-only MCP token) come back with the account, so rotate them
  if they must not.
- **Deleting** an account removes its record and moves its whole directory to
  `data/users/.trash/<timestamp>__<username>/`. Nothing is erased; nothing in the
  app can see it again, and you can put it back over FTP.
- You cannot demote, disable or delete yourself, and the **last enabled admin**
  cannot be removed by anybody — an instance with no admin has no way back except
  editing `data/auth/users.json` by hand.

Sessions live in `data/sessions/`; the cookie is `HttpOnly` + `SameSite=Lax`
(`Secure` in production). All state-changing requests require a CSRF token.

### Language (Slovenian, English, Italian)

The interface — the editor, sign-in and setup, settings, users, trash, `/about`
and the OAuth consent page — is available in **Slovenian**, **English** and
**Italian**. The chooser is at the bottom of the **⋯ menu** (and on the sign-in
page, the consent page and `/about`, because those are pages a person meets
before they have chosen anything).

- **It is UI only.** No memory, tag or stored definition is ever translated or
  rewritten, and the MCP tools and their descriptions stay English: they are read
  by agents, not by people. The one thing that gets a translated *name* is a
  category — the twelve built-ins read "Nastavitve", "Zapiski", "Besedila" — but
  that is a label and nothing else: the directory on disk, the `?category=` in a
  URL, the `category` argument of every API call, the `data-*` attributes the
  editor compares against, the MCP tools and the backup all keep the slug
  (`preferences`, `notes`, `writings`). A category you added yourself has no
  label and is shown exactly as it is stored. The sidebar keeps its order by
  slug, so switching language never shuffles the list.
- **Whose choice is it.** One cookie (`memorydown_lang`) per browser, so it works
  on the sign-in page too and needs no account. Resolution order: the cookie,
  then the browser's `Accept-Language`, then `APP_DEFAULT_LOCALE` (default
  `sl`).
- **Switching** is a plain `GET /ui/language?lang=sl&back=<path>`: one cookie, one
  redirect, no JavaScript and no CSRF token — it changes a display preference,
  nothing else. The return path is always a path inside this instance; anything
  with a scheme or `//` lands on `/ui` instead, so the endpoint can never be used
  as an open redirector.
- **Plurals** are real plurals: Slovenian has four forms (1, 2, 3–4, 5+), English
  and Italian two, so a trash page counts `1 vnos`, `2 vnosa`, `5 vnosov`.
- **Adding a language** is one file: copy `src/I18n/lang/en.php` to
  `src/I18n/lang/<code>.php`, translate the values (same keys, same
  `{placeholders}`, same plural forms), and add the code to
  `I18n\Locale::NAMES`. `tests/unit-tests.php` checks that the key sets,
  placeholders and plural forms of every catalogue still match the English one,
  so a half-finished translation fails the build instead of showing keys in the
  page.

## Public writings API (`/public/writings`)

An optional, read-only, token-gated JSON API for publishing a subset of your
memory to another site (e.g. a personal blog). It only ever reads entries in the
`writings` category that carry `public: true` — nothing else in your memory is
reachable through it. It is disabled by default.

Enable it in `.env`:

```
PUBLIC_API_ENABLED=true
```

and generate a token in the admin UI under **Settings → API tokens**. Each
account has its own, and the token is what decides *whose* writings are served:
one person's key can never read another person's corpus. Your site's backend then
sends it on every request:

```
Authorization: Bearer <your token>
```

| Endpoint | Returns |
| --- | --- |
| `GET /public/writings?limit=50&offset=0` | `{ writings: [{ id, title, archived, tags, created, updated }], count, total, has_more }`, newest-**created** first (an edit never bumps a post) |
| `GET /public/writings/{id}` | `{ writing: { id, title, archived, tags, created, updated, markdown } }` |

The body is Markdown (render it on your site). Responses carry an `ETag` and
`Cache-Control: private`, and answer `If-None-Match` with `304`. An entry can be
both **public and archived** — it stays served, with `archived: true` in the
payload — so you can drop a post from listings without unpublishing it.

To publish: move the entry into the **writings** category and tick **Public** in
the admin UI. The flag is only shown for that category, and is never settable
through MCP, so an agent cannot publish on your behalf. A request without a
token, or with one that belongs to nobody (or to a disabled account), gets `401`;
disabled, the routes return `404`.

The whole `writings` category is **read-only through MCP**: agents can `recall`,
`search_memory`, `read_memory` and `list_memory` its entries, but `remember`
refuses to store into it, `update_memory` and `forget_memory` refuse to touch an
entry that lives there, and nothing can be moved into it. An agent can read your
posts but never create, edit, archive, relocate or delete one — that happens only
in the admin UI. Every other category stays read **and** write for MCP.

### Example

```bash
# List published writings (newest first)
curl -s https://memory.example.com/public/writings \
  -H "Authorization: Bearer $MEMORYDOWN_TOKEN"

# Fetch one writing as Markdown
curl -s https://memory.example.com/public/writings/my-post-a1b2c3 \
  -H "Authorization: Bearer $MEMORYDOWN_TOKEN"
```

Consuming it from your site's PHP backend:

```php
$opts = ['http' => [
    'header' => 'Authorization: Bearer ' . getenv('MEMORYDOWN_TOKEN') . "\r\n",
    'ignore_errors' => true,
]];
$ctx  = stream_context_create($opts);
$list = json_decode((string) @file_get_contents('https://memory.example.com/public/writings', false, $ctx), true);

foreach ($list['writings'] ?? [] as $w) {
    // $w['id'], $w['title'], $w['tags'], $w['created'], $w['archived']
}
```

## Workflows API (`/api/workflows`)

The same shape of API as the writings one, for the other direction: a runner — or
any tool you point at it — can read your workflow definitions over HTTP instead
of the filesystem. It only ever reads the `workflows` category. Disabled by
default, and read-only by construction: only `GET` is routed, so there is no way
to write through it, and the Markdown files stay the source of truth.

Enable it in `.env`:

```
WORKFLOWS_API_ENABLED=true
```

and generate the token in the admin UI under **Settings → API tokens** — it is
per account, exactly like the writings one, and the token decides whose
definitions are served. Requests then send `Authorization: Bearer <token>`.

| Endpoint | Returns |
| --- | --- |
| `GET /api/workflows?limit=50&offset=0[&executable=true\|false]` | `{ workflows: [{ id, title, executable, archived, tags, created, updated }], count, total, has_more }`, newest-**created** first |
| `GET /api/workflows/{id}` | `{ workflow: { id, title, executable, archived, tags, created, updated, markdown, config, instructions } }` |

- **`executable`** is the authorisation flag from `docs/WORKFLOWS.md`: `true` when
  the entry carries the reserved tag, so a runner's discovery query is
  `GET /api/workflows?executable=true`.
- **The list carries metadata only**; the body is in the detail endpoint.
  `markdown` is the body exactly as stored — the YAML block followed by the
  instructions — and `config` / `instructions` are the same content parsed, for
  consumers that would rather not parse it themselves.
- **No verdict is published.** Whether a definition may run is decided by the
  runner's own checks (`docs/WORKFLOWS.md` §8); reading a definition here
  authorises nothing.
- Both endpoints carry an `ETag` and `Cache-Control: private`, and answer
  `If-None-Match` with `304`. A request without a token that belongs to an
  enabled account gets `401`; disabled, the routes return `404`.

```bash
# The definitions a runner is allowed to execute
curl -s "https://memory.example.com/api/workflows?executable=true" \
  -H "Authorization: Bearer $MEMORYDOWN_WORKFLOWS_TOKEN"

# One definition, configuration and instructions
curl -s https://memory.example.com/api/workflows/jutranji-pregled-poste-a1b2c3 \
  -H "Authorization: Bearer $MEMORYDOWN_WORKFLOWS_TOKEN"
```

Treat the key like a password: whoever holds it can read your automation
surface — the instructions, the allowed tools and the schedules.

## Workflows (`workflows`)

The `workflows` category holds two different things, told apart by one tag:

| Entry | Meaning |
| --- | --- |
| in `workflows`, **no** `executable` tag | a note, draft or description of a process. Never executed. |
| in `workflows`, **with** `executable` | a workflow definition a runner (see below) may execute |

A definition keeps its instructions in natural language in the body, under a
small YAML block that carries its operational configuration. Creating a new
memory in `workflows` in the admin UI **pre-fills that body** with the canonical
template, so the shape is never guessed:

````markdown
# Preverjanje e-pošte in koledarja

```yaml
# schedule: "0 7,12 * * *"
timezone: Europe/Ljubljana
mode: dry-run
allowed_tools:
  - calendar.search_emails
  - calendar.get_events
llm_provider: opencode-go
llm_model: <model-id>
# llm_temperature: 0.2
```

## Namen

TODO: kaj naj workflow naredi in zakaj.

## Navodila

1. TODO: koraki, ki naj jih izvajalec izvede.
````

- **Configuration lives in the body, not in the frontmatter.** MemoryDown
  rebuilds the frontmatter from a fixed set of keys on every save, so any other
  key there is dropped by the next autosave; the body survives every write. The
  block must be the first thing in the body — the title is a separate field and
  is written as the `# …` heading above it.
- **`mode`** is `dry-run` (read-only: it reports what it *would* do), `apply`
  (may change things, each mutating action confirmed by you) or `yolo` (every
  tool on `allowed_tools` runs at once, with no proposal and no confirmation —
  including sending mail and deleting). It defaults to `dry-run`, so a newly
  activated workflow cannot write anything by accident.
- **`yolo` is not automatic.** It takes effect only when the *runner* has its own
  switch on (`AIORCH_ENABLE_YOLO=true` in the runner's environment); without it a
  `yolo` definition runs exactly as `apply`. That switch belongs to the runner:
  MemoryDown never reads it, so setting it in this application's `.env` does
  nothing. It is per instance — one value stops every unattended run — and a
  definition cannot turn it on, which makes `mode: yolo` and the switch two
  deliberate human acts rather than one.
- **`schedule`** is a 5-field cron expression in `timezone` (default
  `Europe/Ljubljana`); omit it for a manual-only workflow. The template leaves it
  commented out, so a new definition starts manual.
- **`allowed_tools`** is the allowlist of tools the workflow may call. Anything
  not listed is refused, and every tool that changes state needs your explicit
  confirmation at the moment it is called — except in `yolo`, where the allowlist
  is the only limit left. Besides individual ids, `*` (every tool of every
  connected server) and `<server>.*` (e.g. `calendar.*`) are accepted, and a
  single id needs no list (`allowed_tools: "*"`). Write `*` in quotes
  (`- "*"`), because a bare `*` is a YAML alias that a runner's YAML parser
  rejects. A wildcard is the one thing in a definition that widens over time — a
  tool a server offers tomorrow is already covered by today's `*` — so a run has
  to report how many tools it matched.
- **`llm_provider` / `llm_model` / `llm_temperature`** name the model to run with
  and how creative it may be (0–2). Left out, the runner uses its own defaults.
- **`run_if`, `mail_context`, `mailbox`, `mail_account` and `mail_mark_read`** are optional
  conditions and context the runner applies before it calls the model.
  `run_if: unread_mail` starts a run
  only when unread mail arrived since the last successful run, `run_if:
  unread_mail_any` when there is any unread mail; `mail_context: unread` asks the
  runner to put unread messages into the prompt; `mailbox` names the folder to
  read (default `INBOX`); `mail_account` names the runner's native mailbox account
  (for example `school`), and an empty value uses the runner's default account or its
  MCP server; `mail_mark_read: true` lets the runner mark the messages
  it used as read (default `false`, and it must be an unquoted `true`/`false` —
  `"true"` is a YAML string a runner refuses). Absent or empty means the runner's
  default. They are conditions, not permissions: they can skip a run, and they
  never add a tool to `allowed_tools` or change `mode`.
- **The template is a draft on purpose**: it still contains `TODO` and a
  placeholder model, which a runner refuses to execute. Once enabled, the editor
  shows the same verdict you would get — *a runner may execute this definition*,
  or the list of reasons it would refuse — so a half-filled definition cannot
  look finished.
- **The `executable` tag is offered only in `workflows`**: outside it the admin
  UI does not suggest it and the admin API refuses it, and an activated workflow
  cannot be moved out of the category until the tag is removed. That is the same
  permission seen from the other side — a runner only ever looks in `workflows`.
- **Pause** a workflow by archiving it (the *Archived* checkbox) or by removing
  the tag.

Nothing in MemoryDown runs anything yet: this is the definition format and the
rules a future C#/.NET Worker Service will follow.
[`docs/WORKFLOWS.md`](docs/WORKFLOWS.md) is the normative document (in
Slovenian): the full field list, the validation rules a runner must apply before
executing, and the safety model. A runner that cannot read your filesystem can
fetch definitions through the read-only [workflows API](#workflows-api-apiworkflows)
instead — same Markdown, one more way to read it.

## Search index

Search uses a **disposable SQLite FTS5 index** (one per account, at
`data/users/<username>/index/memory.sqlite`). Markdown stays the source of truth;
the index is a cache. It rebuilds automatically when the corpus changes, can be
rebuilt via `POST /ui/reindex`, and falls back to a direct `.md` scan when
`pdo_sqlite`/FTS5 is unavailable. Deleting it loses nothing.
Every `.md` file is indexed, including archived memories (archiving sets an
`archived: true` frontmatter key; the file is never moved or hidden). Search
results carry a ranked **snippet** taken from the index; the `read_memory` MCP
tool and the admin editor read the file itself, which is where the complete body
comes from.

Matching is **diacritic-insensitive**: typing `posta` finds `pošta` and the
other way round. Both engines agree on that — FTS5's `unicode61` tokenizer drops
diacritics, and the direct scan folds them through `MemoryDown\Memory\Text` —
but snippets are always cut out of the original Markdown, so they keep the
spelling that was stored. When a result omits the body (search results and
`list_memory`), it carries `chars` instead: the entry's size in characters, so
an agent can tell a 500-character note from an 11,000-character one before
deciding to read it.

## Backup, trash & restore

### Download a backup

In the admin UI, **Backup** (or `GET /ui/backup`) downloads a zip of every file in
*your* memory directory, named `memorydown-<username>-backup-YYYY-MM-DD-HHMM.zip`.
An admin can fetch any account's memory with `GET /ui/backup?user=<username>`, or
from the *Users* page — that read-only download is the one thing an admin can do
with somebody else's memory. The zip contains:

| In the zip | Not in the zip |
| --- | --- |
| `memory/**` — every `.md`, the root files, and `.trash/` | the search index (disposable, rebuilds itself) |
| `MANIFEST.json` — when it was made, from which version, which account, how many memories | `data/sessions/`, `data/logs/` |
| `RESTORE.txt` — the instructions, so the zip explains itself later | `data/auth/` and `.env` — **never included**, so a download can never leak a credential or another account's data |

**Restore:** unzip it and upload the `memory/` folder so its contents land in
that account's memory directory (`data/users/<username>/memory`, keeping the
category subfolders). That is the whole procedure: the Markdown files are the
source of truth, and the search index rebuilds itself on the next search or
`POST /ui/reindex`.

Restoring `memory/` alone is always enough to bring that person's memories back.
It does not bring back accounts (`data/auth/users.json`, so a password has to be
set again) or `.env` (which you re-enter by hand) — worth knowing before you need
it.

A download is a point-in-time copy, and nothing schedules it for you: take one
whenever you are about to do something you might regret. Each account's memory
directory is also just a directory, so copying it over FTP or your host's file
manager is equivalent.

### Deletes are recoverable

Deleting a memory — the **Delete** button, or an agent calling `forget_memory` —
moves the file to that account's `.trash/` instead of deleting it. The trash lives
at `/ui/trash`, where each entry shows where it came from and can be **Restored**
to its original category or **Deleted forever**. **Empty the trash** clears the
whole thing; that is the only operation in MemoryDown that really destroys data.

Trashed entries are invisible everywhere else — the editor, search, `recall`,
`list_memory` and the public writings API all ignore `.trash/`, because a
dot-prefixed name can never be a category. If the trash directory cannot be
written, a delete **fails with an explanation instead of destroying the entry**,
which is the point of having one.

Deleting an **account** follows the same rule one level up: its record goes, and
its whole directory is parked in `data/users/.trash/<timestamp>__<username>/`.

## OAuth & connecting ChatGPT

MemoryDown is its own OAuth 2.1 authorization server, one per instance, shared by
every account.

| Endpoint | Purpose |
| --- | --- |
| `/.well-known/oauth-protected-resource` and `.../mcp` | RFC 9728 resource metadata |
| `/.well-known/oauth-protected-resource/mcp/all` | RFC 9728 metadata for the admin connector |
| `/.well-known/oauth-authorization-server` / `/.well-known/openid-configuration` | RFC 8414 / OIDC discovery |
| `/oauth/authorize` | Consent page (sign in as the account to connect) |
| `/oauth/token` | Token endpoint |
| `/oauth/revoke` | Revocation endpoint (RFC 7009; always answers 200) |
| `/oauth/register` | Dynamic client registration (RFC 7591) |

Clients register via **DCR** (like a typical MCP server) and run the
authorization-code + PKCE flow. CIMD is not advertised but is accepted as a
fallback for allow-listed origins. Public clients only (`none` + PKCE).

The consent page asks for a **username and password** — your account, the same
one you use at `/ui` — and the token that comes out is bound to that account
(OAuth `sub`). So the endpoint is one URL for everybody, and *who you sign in as*
decides whose memory the connection reaches; a token stops working the moment
that account is disabled or its password changes. MCP transport sessions are kept
per account too, so a session belonging to one account cannot be resumed by
another.

To connect ChatGPT: enable **developer mode**, create a new connector, enter your
server URL (e.g. `https://memory.example.com/mcp`), choose **OAuth**, then sign in
as the account that connection is for and approve. The server answers MCP at both
`/` and `/mcp`, so it works whether ChatGPT probes the base URL or the path.

After connecting, paste the block from [`CHATGPT-INSTRUCTIONS.md`](CHATGPT-INSTRUCTIONS.md)
into ChatGPT's custom instructions so it uses MemoryDown by default instead of its
built-in memory.

### The admin connector

An administrator can add a **second** connector that serves every enabled account
at once:

```
https://memory.example.com/mcp/all
```

It is the same seven tools; each one gains an `owner` argument (an account name).
Reads (`search_memory`, `recall`, `read_memory`, `list_memory`) cover every
enabled account when `owner` is omitted, one account when it is given, and each
result says which account it came from. Writes (`remember`, `update_memory`,
`forget_memory`) go to `owner`, or to your own account when it is omitted.

Things worth knowing before you point an agent at it:

- **It is a separate connection with its own consent.** `/mcp/all` is its own OAuth
  audience, so a token minted for `/mcp` is refused there (and the other way
  round). Add it as a second connector and sign in as the admin account.
- **Non-admins are refused with `403`**, not sent back into OAuth: the connection
  simply is not available to them. Demoting or disabling the admin kills the token
  with the next role/epoch change.
- **Disabled accounts are invisible** — not searched, not listed, not readable,
  not writable. Data is untouched and comes back when the account is re-enabled.
- **A cross-account delete goes to that account's trash**, where only its owner can
  restore it; treat it as permanent.
- The settings page (`/ui/settings`) shows both URLs, so there is nothing to
  memorise.

The ordinary `/mcp` connector never offers `owner`: the argument is not in its tool
schemas at all, so an agent there cannot even ask for another corpus.

### Server-to-server clients: the read-only MCP token

An application that calls MemoryDown from its own server (for example an AI
assistant inside another web app) cannot walk through the OAuth consent page. It
can use a static **read-only MCP token** instead:

1. Set `MCP_READ_TOKEN_ENABLED=true`.
2. Create an account that holds only what the client may read (e.g. `predmeti`
   for course material), so the token can never reach anybody's personal memory.
3. Generate the token for that account: *Settings* when signed in as it, or
   *Users → Password, tokens & delete* when an admin hands one out for another
   account.
4. Point the client's MCP connection at `https://memory.example.com/mcp` (the base
   URL works too) and send `Authorization: Bearer <token>` on every request.

```bash
curl -s https://memory.example.com/mcp \
  -H "Authorization: Bearer $MCP_READ_TOKEN" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"my-app","version":"1.0"}}}'
```

What that connection can and cannot do:

- **Read only, by construction.** It has four tools — `search_memory`,
  `read_memory`, `recall`, `list_memory`. `remember`, `update_memory` and
  `forget_memory` are not registered on it at all, so no prompt can make the model
  call them, and its server instructions never ask it to write.
- **One account.** The token's account decides whose memory is served; private
  entries stay hidden, as on every connector.
- **Not on `/mcp/all`.** The admin connector answers it with the ordinary `401`
  challenge.
- **Its own MCP sessions** (`data/sessions/mcp/<account>/read`), so a session
  cannot be carried over to or from an OAuth connection of the same account.
- **Revocation.** Rotating or clearing the token, or disabling or deleting the
  account, stops it on the next request. A **password change does not**: it is
  an integration credential, and a routine password change must not cut off a
  running integration. Re-enabling a disabled account brings the same token back.
- With the switch off, the token is answered like any unknown token (`401` with
  the OAuth challenge); `/mcp` keeps working for OAuth clients either way.
- The token value is never logged; each use is logged as `mcp.auth.read_token`
  with the account name.

## Testing & diagnostics

```bash
curl -s https://memory.example.com/health
composer test              # unit tests + full protocol chain
php tests/unit-tests.php   # frontmatter (incl. CRLF), path guards, accounts, migration, search query, rate limiter
php tests/run-tests.php    # chain: health → discovery → 401 → DCR → consent → token → MCP → tools → accounts → admin connector → read-only token → revocation → rate limits → traversal
```

`/health` reports `checks.users` (how many accounts exist) and
`checks.search_index.engine` as `sqlite-fts5` (indexed) or `direct` (fallback),
plus `checks.log_bytes` and `checks.disk_free_bytes` so a filling disk is
visible before it breaks anything. `/health/mcp` lists the tools, both endpoints
and whether MCP session storage is writable.

`/health` reports `checks.search_index.engine` as `sqlite-fts5` (indexed) or
`direct` (fallback).

## Security notes

- **Accounts are the isolation boundary.** Every account's memory lives in its
  own directory, with its own store, its own search index and its own MCP
  sessions, and a bearer token names the account it may act as. There is no
  query, path or tool call that reaches across that line except through the admin
  connector (`/mcp/all`, admin role, its own audience, `owner`-labelled results),
  and the admin UI does not offer a convenient way around it either: an admin can
  download another account's memory, never browse or edit it.
- Memory paths are whitelisted (categories/ids by regex plus canonical-path
  containment); traversal and deletion outside the memory root are rejected.
  Account ids get the same treatment, because an id is a directory name.
- `writings` is read-only through MCP: the write tools refuse to create, edit,
  move into or delete entries in that category.
- **Private entries are hidden from AI, not encrypted.** `private: true` keeps an
  entry out of every MCP tool (including the admin connector), out of
  `/public/writings` even if it is also `public`, and out of `/api/workflows`. Only
  the admin UI can set or lift the flag. The file is still plain Markdown on disk,
  so it is readable in Obsidian, in the backup zip and by anyone with filesystem
  access.
- The `executable` tag is reserved and human-only: it can only be added in the
  admin UI, and `remember`, `update_memory` and `forget_memory` refuse to touch
  any entry that carries it. A workflow definition cannot be created, rewritten,
  moved, archived or deleted by an agent — only proposed, for you to activate.
- Passwords are stored as one-way hashes and never logged. Each account has one,
  used for both the admin UI and the MCP consent page.
- Sessions and OAuth tokens carry the account's **credential epoch**: changing a
  password, changing a role, disabling or deleting an account invalidates every
  session and OAuth token it held, without a sweep and without a daemon.
  Re-enabling an account does not revive them. API tokens (`writings`,
  `workflows`, `mcp_read`) carry no epoch: rotating or clearing one revokes it,
  disabling or deleting the account stops it, and a password change does not.
- The **read-only MCP token** is the one static credential `/mcp` accepts besides
  OAuth. It is off unless `MCP_READ_TOKEN_ENABLED=true`, refused on `/mcp/all`,
  and its connection has no write tools registered, so whatever its client's
  model is told, it cannot change memory.
- **Refresh tokens are rotated** on every use, and presenting one that was
  already rotated revokes its whole family — the replacement stops working too.
  The error returned is the same plain `invalid_grant`, so the replay is never
  confirmed to the caller.
- **`POST /oauth/revoke` (RFC 7009)** always answers `200`, whether or not the
  token existed, so it can never be used to test which token values are live.
- **HSTS** (`Strict-Transport-Security`) is off by default: set
  `HSTS_ENABLED=true` only on a deployment that is permanently HTTPS, because a
  browser that has seen the header will refuse plain HTTP to that host for a
  year.
- Deleting is soft at both levels: memories move to `memory/.trash/`, accounts
  move to `data/users/.trash/`, and a broken trash directory fails the delete
  rather than silently unlinking the file.
- The backup download is session-guarded and contains **only** one account's
  `memory/**` — no accounts, no auth state, no `.env`, no tokens, no other
  account. It is a plain `GET`, so a hostile page could make your browser start
  that download, but it cannot read the response; the bytes land on your own disk.
- Access tokens are audience-bound to the requested `resource`; tokens and codes
  are stored only as SHA-256 hashes, and API tokens are held in `data/auth/`,
  which is never web-readable and never part of a backup.
- Secrets are never logged; error messages are also scrubbed in the admin UI
  before they reach the log.
- All responses carry security headers; the admin pages use a `script-src 'self'`
  CSP, every other route keeps `default-src 'none'`.
- The consent page always requires a password, so it is never click-through-only.
- The OAuth token and consent endpoints, and the admin sign-in and first-run
  setup forms, are rate-limited per IP (file-backed, no daemon). The IP limit
  covers what the session-based login lockout cannot — an attacker dropping the
  cookie — so both stay in place. Disable with `RATE_LIMIT_ENABLED=false`.
- `app.log` rotates itself at `LOG_MAX_BYTES` (one `.1` file kept), and
  `/health` reports `log_bytes` and `disk_free_bytes`, so a full disk shows up
  in diagnostics before it breaks a save.
- `.env` and other dotfiles/config are denied by the root `.htaccess`, and the
  preferred deployment keeps them outside `public_html/` entirely.

## Limitations

- Keyword/BM25 search — no embeddings or vector search.
- Public OAuth clients only (`none` + PKCE). Revoking a single connection is
  done at the RFC 7009 revocation endpoint; revoking *everything* an account
  holds is done by disabling the account, which stops its sessions and tokens
  at once. A password change invalidates sessions and OAuth tokens only; the API
  tokens, the read-only MCP token included, are rotated or cleared on their own.
- Accounts are single-owner: one instance per household/team, not a hosted
  multi-tenant service. There is no self-service sign-up (an admin creates
  accounts) and no per-account quotas.
- `mcp/sdk` is pre-1.0 (experimental); pin it in `composer.lock`.

## Troubleshooting

- **`composer install` says PHP version mismatch** — you ran Composer with an
  older PHP; use 8.2+, or pin `platform.php` to the host version.
- **Search shows `engine: direct`** — `pdo_sqlite` is not enabled; the app still
  works, searching files directly.
- **The disk is filling up** — `/health` reports `log_bytes` and
  `disk_free_bytes`. The log rotates itself at `LOG_MAX_BYTES` (one `.1` file
  kept); everything else that grows is memory, so prune entries or empty the
  trash.
- **`/ui` returns `internal_error`** — check `data/logs/app.log`; usually
  `data/sessions/` or the account's `data/users/<username>/` not writable, or
  `vendor/` not uploaded.
- **`/ui` shows the setup page even though you set credentials in `.env`** — the
  instance has no accounts and those variables are seed material; seeding happens
  once, and a store that was deleted afterwards is *unowned* on purpose. Create
  the admin with `/ui/setup` (it needs `ADMIN_SETUP_TOKEN` if you set one).
- **An MCP client says the token is invalid after you changed your password** —
  expected: every token of that account is invalidated by the change. Reconnect
  (or re-run the consent flow) and it will work.
- **A user's memory seems to be missing** — check
  `data/users/<username>/memory`; `data/users/.trash/<stamp>__<username>/` holds
  a deleted account's directory, and that account's `memory/.trash` holds its
  deleted entries.

See `AGENTS.md` for the project's core principles and constraints.
