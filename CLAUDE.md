# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

TinyCash is a self-hosted PHP/MySQL (or SQLite) accounting + inventory system for small
Danish businesses: invoicing, expenses, double-entry bookkeeping, VAT (moms) reporting,
bank import/reconciliation, and Danish e-invoice (OIOUBL) export. There is **no build step,
and no package manager** (tests: see below) — it is a flat set of PHP scripts served directly by
Apache/Nginx. The working copy is not a git repository.

The code and comments are written in **Danish**. User-facing strings are English keys
resolved at runtime through the translation layer (see below).

## Running & debugging

- **Config lives in `inc/data/env.ini`** (parsed with `parse_ini_file`; `inc/env.ini` and `../env.ini` are older fallbacks). `ACTIVE_DB` picks the
  active section: `[mysql_config]` or `[sqlite_config]`. This file holds real secrets
  (DB password, mail IMAP passwords, `OPENAI_API_KEY`) — treat it as sensitive; it is the
  single source of connection settings. `login.php` can override the engine per-session via
  `$_SESSION['db_type']`, but credentials always come from `env.ini`.
- **Run locally:** configure `env.ini`, then `php -S localhost:8000` from the project root and
  open `index.php`. SQLite mode auto-creates `inc/data/tinycash.sqlite` (`DB_PATH` is relative to `inc/`); fresh setup scripts live
  in `setup/` and `db-setup/`.
- **Debug output is off by default.** Append `?Debug=true` to any URL to force
  `display_errors` + `E_ALL` (handled in `inc/db_connect.inc.php`). PHP errors are logged to
  `inc/data/system_errors.log`.
- **First-time DB setup** (from `db-setup/README.md`, all idempotent, admin-only except the
  first): `init_demo_data.php` (minimal tables + demo data + `admin`/`eventyr123`), then
  `create_all_tables.php` for the remaining tables. Keep `db-setup/`: the migration page (`run_migrate.php`) and the
  multi-ledger feature use it after setup.

## Deploy

Use `php tools/deploy.php`. FTP targets and logins live in `inc/data/deploy_targets.json`, which is never deployed or zipped; a `"locked": true` target is always refused.

| Command | What it does |
|---|---|
| `--list` | Lists the targets |
| `--status` | Out-of-sync count per installation, by timestamps only |
| `<name>` | Plan only (dry run) |
| `<name> --go` | Upload, then check sync, migrations per ledger and a page crawl |
| `<name> --check [--migrate]` | The checks only; `--migrate` runs the missing migrations |

How `--go` treats files:
- Only program files are uploaded (the same choice as `build_update_zip.php`), each with the local mtime set by MFMT.
- If the server's copy is newer, the tool compares content. Identical content only gets its timestamp fixed. Different content is a conflict and needs `--force`.
- `--delete` never touches a folder that doesn't exist locally, or a target's `skip_dirs`.
- Always deploy all changed files together.

## Tests

Run it in four combinations before a deploy:
- `php tools/tests/run_tests.php` (SQLite)
- `php tools/tests/run_tests.php --mysql` (a throw-away `tinycash_test_<pid>` DB on the local MariaDB, root@127.0.0.1:3306, dropped afterwards)
- the same two with `C:\php-8.5\php.exe`, which is the server's PHP version

Step 6b checks access:
- `tools/tests/access_check.php` compares every page that can write a voucher with `tools/tests/access_baseline.json`. A new posting page, or a weaker gate, fails the test.
- A level 1 user crawls all pages: level 3 pages must deny access, and the ledger must be unchanged after it also POSTs to the gated posting pages.
- A new posting page: decide its level and add it to the baseline (`access_check.php --write` rewrites the baseline from the current code).

Step 6b also runs `tools/tests/sql_lint.php`:
- It follows `$_GET`/`$_POST`/`$_REQUEST`/`$_COOKIE` through assignments into the SQL text of `DB::query()`/`prepare()`/`prepare_and_execute()`.
- A value counts as clean after a cast, `intval`, `DB::escape`/`real_escape_string`, a `tc_*` validator, or a whitelist check (`in_array`/`preg_match`).
- The baseline `sql_lint_baseline.json` is empty, so any new finding fails the test.
- Fix a finding with `DB::prepare_and_execute($conn, $sql, [$x])`. `json_encode()` and `trim()` do NOT make a value safe.
- `--explain` shows where the value came from.

`php tools/tests/run_tests.php` (CLI, ~45 s) builds an isolated SQLite DB in the temp folder (env `TINYCASH_TEST_DB`,
honoured only for `cli`/`cli-server` in `inc/db_connect.inc.php`), runs a fresh install, every migration twice, the
extended demo data, `tools/tests/functional_tests.php` (posting, payments, credit notes, reminder fees, stock, ledger
invariants) and an HTTP crawl of all pages via `php -S` (status + PHP warnings with `?Debug=true`). The real DB and
`backups/` are never touched. `--keep` keeps the test DB, `--port=N` changes the port. Add a `t('name', fn)` to
`functional_tests.php` for new posting logic; run the suite before deploying.

Step 7 validates every posted invoice/credit note as **OIOUBL 2.1** (`inc/oioubl.inc.php`, used by `export_oioubl.php`)
against Erhvervsstyrelsen's official XSD + schematron 1.17.2 in `tools/tests/oioubl/`
(`php tools/tests/oioubl_validate.php file.xml` also works standalone). The schematron is XSLT 2.0, which PHP can't
run — it uses SaxonJS under node: `npm install --prefix tools/tests/xslt --ignore-scripts` (pinned to 2.5.0, the
last version that runs on the local Node 14). Without it step 7 is skipped. The compiled rules are cached in
`tools/tests/xslt/cache/` (~1½ min to rebuild when the XSL changes).

Step 7b validates the same documents as **Peppol BIS 3** (`inc/peppol.inc.php`, used by `export_peppol.php`).
- It checks them against the UBL 2.1 XSD, the EN 16931 rules and the Peppol rules (BIS 3.0.22).
- The `.sch` files are in `tools/tests/peppol/`. `php tools/tests/peppol_validate.php file.xml` also works on its own.
- The schematron is turned into XSLT with the ISO skeleton (`tools/tests/peppol/iso/`) under SaxonJS, then cached in `tools/tests/xslt/cache/peppol/`.
- Only `fatal` counts as an error.

## Page architecture

Every user-facing page is a standalone `.php` file in the project root that follows the same
include + render sequence:

```php
require_once 'inc/auth.inc.php';        // session, auth gate, language switch
require_once 'inc/db_connect.inc.php';  // env.ini -> $conn, DB class, get_settings()
require_once 'inc/menu.inc.php';        // showMenu()
require_once 'inc/php2htm.lib.php';     // htm_* HTML builders (pulls in core_utils, help, htm_page)

htm_Header(capt: '@Page Title', mwidth: 1000);
showMenu();
htm_Card_(capt: '@Section', wdth: 1000);
// ... page body, built with htm_* helpers ...
htm_Card_end();
htm_Footer();
```

Root files pair a view (`*_edit.php`, `*_list.php`, `*_view.php`) with a POST handler
(`*_actions.php`, `*_action.php`, `*_save.php`) that processes the form and redirects back.

## Key conventions (from `inc/Kodestandard.txt`)

- **All HTML is generated through the `htm_*` functions** in `inc/php2htm.lib.php` (and
  `inc/htm_page.lib.php` for header/footer) — do not hand-write markup in pages. Use `'`
  for PHP strings, `"` for HTML attributes.
- **Call `htm_*` functions with named arguments** (PHP 8 named params), e.g.
  `htm_Card_(capt: '@X', wdth: 1000)`.
- Parameter names are a fixed vocabulary of **4-character keys** (`capt`=caption, `labl`=label,
  `wdth`=width, `hint`=tooltip, `echo`=return-vs-print, `form`, `icon`, …). The full list is in
  `inc/Kodestandard.txt` — match it when adding parameters.
- Line 1 of each PHP file is the file's own version and nothing else: `<?php # /path v:X.Y.Z d:YYYY-MM-DD i:evs`.
  When you change a file, raise its patch number once per working day and set `d:` to today. Description goes on line 2 and below.
  The program version is `APP_VERSION` / `APP_DATE` in `inc/db_connect.inc.php`. Only the user changes it.
- **Redirect + status message:** a handler ends with `redirect($url, '@Message', 'success'|'error'|'warning'|'info')`
  (`inc/php2htm.lib.php`). It stores a session flash shown once above the next page's first `htm_Card_()`
  (fallback `htm_Footer()`; pages with their own `<head>` call `flash_render()`). Do **not** add new
  `?msg=`/`?err=` query flags. Dynamic text: `sprintf(lang('@...'), ...)`, and `htmlspecialchars()` any user/DB data.
- **Actions started by a link are POST:** the header JS (`htm_ActionLinkJs()`) turns a click on an action link into a
  POST with the CSRF token, and `inc/auth.inc.php` refuses an action as GET. Files named `*_action(s).php`,
  `*_duplicate.php`, `send_*.php` are actions automatically; a page that both renders and acts (e.g. `?del=`) must be
  listed in `csrf_get_actions()`. From JS use `tcPost(url)`, never `location.href = action_url`.
- **Shared helpers in `inc/db_connect.inc.php` — use them instead of hand-rolled code:**
  numbers `fmt_dk($n, $dec=2)` (display, 1.234,56) / `fmt_dk_input()` (input/CSV, 1234,56) — `number_format` only
  for machine formats (OIOUBL/SAF-T); schema `db_has_table()` / `db_has_column()` (cached per request, cleared
  automatically by ALTER/CREATE/DROP through `DB::query`); settings `setting('key', $default)` / `get_settings()` (write only with `setting_set($conn, $key, $value)` / `setting_delete()`)
  (cached, cleared by any write to `settings` through the DB class); input `tc_num($raw, $min, $max)`, `tc_pct()`,
  `tc_is_date()`, `tc_account_ok()`, `tc_project_ok()`, `tc_customer_ok()` (null/false = invalid).
  **Open invoices / amount owed:** `invoice_open_sql($conn)` (+ `invoice_total_sql()`, `invoice_paid_sql()`) with
  `WHERE invoice_open_where()` in lists, `invoice_open_dkk()` per invoice — never a hand-written copy of the formula, and never
  `inv_status = 'sent'` as "open" (a credited invoice can still owe a fee; a paid one can be overpaid).
  **Writing a voucher:** a function that writes journal + ledger (+ follow-up rows) runs in `DB::transaction($conn, fn)` — nested
  calls become savepoints, so it is atomic whether or not the caller has a transaction (the ledger is append-only).
  The journal row is always made with `journal_insert($conn, $date, $raw_text, $type, $voucher = null, $proj = null, $currency = null)`
  (voucher number, currency, `created_by`; throws on failure; returns `[$jou_id, $voucher_no]`) - never a hand-written `INSERT INTO journal`.
  Customer-facing documents: `inc/doc_paper.inc.php` — `doc_customer_lang()`, `doc_lang_push()/doc_lang_pop()`,
  `doc_company()`. New queries that take user text use `DB::prepare_and_execute()` with `?` parameters.
- **Confirmations in an on*-attribute:** `onclick="' . htm_confirm_js('@Text') . '"` (or `htm_confirm_js($text, "tcPost('url')")`
  for "ask, then act") - never hand-escape with `addslashes`/`htmlspecialchars`/`json_encode` (one wrong order and an
  apostrophe or `"` in the text silently skips the confirm). In a `<script>` block use `confirm(<?= json_encode(...) ?>)`.
- **Shared CSS/JS lives in `assets/`** (`tinycash.css`, `tc-menu.css`, `tc-head.js`, `tc-foot.js`, `tc-table.js`, …), so the
  browser caches it. Link it with `tc_asset('assets/x.js')` (`inc/htm_page.lib.php`), which adds `?v=filemtime` and `../` for pages in
  sub-folders. Only dynamic values (CSRF token, `lang()` texts, page width) stay inline, e.g. `window.tcMenuCtx`, `notepadTxt`.
- **Field tooltips:** `htm_Field` with an `@` label and no `hint` looks the tooltip up in `inc/field_hints.inc.php`
  (`'page.php|@Label'` first, then `'@Label'`). Add new hints there, and only for fields that aren't self-explanatory.
  Country-specific placeholders come from `inc/country.inc.php`: `tc_id_example()`, `tc_iban_example()`, `tc_bank_example()`.
- Muted explanatory text under a card heading: `htm_Note($html, $styl)` — not a hand-written `<p style="color:var(--text-muted)">`.
- **Comments explain why the code is the way it is, in 1–3 lines** — no bug-round history (`§bugs-batch-…`, `[[…]]`,
  "runde 28"). The full history removed on 2026-11-04 is in `tools/kommentar_historik_2026-11-04.txt`.
- After adding UI text, run `php tools/missing_translations.php --where` — an empty Danish translation shows the
  English key to Danish users.

## Translation / i18n

- `lang('@Some English text')` (defined in `inc/core_utils.lib.php`) resolves keys against
  `json-data/languages.json`, keyed by the current `$_SESSION['lang']` (default `da`). Keys are
  the English source string prefixed with `@`; if a translation is missing it falls back to the
  key with the `@` stripped. Wrap every user-visible string in `lang()`.
- `tools/extract_translations.php` / `translation_manager.php` scan the codebase and keep
  `languages.json` in sync across the supported languages.

## Database access layer

**Never call `mysqli_*` or PDO directly** — go through the static `DB` class in
`inc/db_connect.inc.php`, which abstracts over MySQL and SQLite so the same code runs on both:

- `DB::query($conn, $sql)`, `DB::fetch_assoc($res)`, `DB::fetch_row($res)`, `DB::num_rows($res)`,
  `DB::free_result($res)`, `DB::escape($conn, $s)`.
- `DB::insert($conn, $table, $data)`, `DB::update($conn, $table, $data, $whereField, $whereValue)`,
  `DB::prepare($conn, $sql)`, `DB::prepare_and_execute($conn, $sql, $params)`.
- Transactions: `DB::begin_transaction`/`DB::commit`/`DB::rollback` — use these for
  multi-statement operations that must be atomic (e.g. cancelling a posted expense while
  syncing the journal).
- Branch on engine with `DB::is_sqlite()`. Globals in play: `$conn`, `$db_type`, `$pdo` (SQLite).
- SQLite `SELECT`s return a `SQLiteBufferedResult` so `num_rows()` + repeated `fetch_assoc()`
  behave like MySQLi's buffered results. Prefer `DB::query` over raw PDO to keep this behavior.

`get_settings($conn)` returns the `settings` table as a key/value array; `CONF_DATE_FORMAT`
and `$global_settings` are defined during connect. `is_date_locked($conn, $date)` enforces the
accounting lock date.

The only database layer is the `DB` class in `inc/db_connect.inc.php` (the old `inc/db.lib.php`/`getDb()` was removed 2026-11-24). Direct `mysqli_*`/`$pdo` only where a second connection is needed on purpose: `account_manage.php` (lists databases on the server) and `backup_restore_worker.php` (restore).

## Auth & access control

`inc/auth.inc.php` runs on every page: it starts the session (`TCC_V100_SESSION`), enforces
inactivity timeout, redirects to `login.php` when not logged in, and applies user levels.
Set `$rLev` (required level) **before** including `auth.inc.php` to gate a page;
`deny_access_gracefully()` renders a styled "access denied" page. Levels are `1`–`3`
(`$_SESSION['user_level']`); admin/migration scripts require level `3`.

## Data model (core tables)

`accounts` (chart of accounts) + `vat_codes`; `customers`, `products` (with `prod_stock` auto
-adjusted on invoicing); `invoices` / `invoice_lines`; `expenses`; **`journal` + `ledger`**
(double-entry postings — the accounting core); `transactions`; `bank_statement_temp` (bank
import staging) → reconciliation; `settings`, `users`, `login_log`, `fiscal_years`, `projects`.
Full column reference is in `inc/Kodestandard.txt`. Attachments live in `uploads/` and
`storage/`; backups in `backups/`.

## Migrations

Schema changes are applied via one-off, idempotent (`IF NOT EXISTS` / column-existence checks)
scripts, not a migration framework: `db-setup/db_migrate.php` (registry of `ALTER TABLE`s recorded
in `system_migrations`), plus individual `db-setup/migration_*.php` and `db-setup/migrate_*.php`
files (all migration one-offs now live under `db-setup/`). Each starts with
`chdir(dirname(__DIR__))` + the admin gate so it runs correctly from the subfolder. When adding a
column, follow the existing pattern — check for the column on both engines before altering, and
record the migration key.

## `tools/` and one-time scripts

`tools/` holds developer utilities (code collectors producing `collected_*.txt`, a file
dependency analyzer, unused-file finder, translation extractor) — not part of the runtime.
`setup/` and `db-setup/` are install/migration scripts meant to be deleted after setup.

## Regulatory context

Danish bookkeeping-law (bogføringsloven) compliance is a core requirement. These safeguards are in place, and changes to
posting, deletion or backup logic must keep them:
- **Append-only ledger:** a posted voucher is never deleted or edited; it is cancelled with a reversing voucher. The PHP
  code enforces this, and `create_append_only_triggers()` adds best-effort DB triggers as a second guard.
- **Voucher numbers:** `journal_insert()` gives every journal row a unique, gap-free voucher number.
- **Period lock:** `is_date_locked($conn, $date)` refuses postings on or before the lock date.
- **Backup:** `inc/auto_backup.inc.php` makes an encrypted backup at least weekly when anything changed, kept in
  `backups/`, with an optional off-site copy by mail.
The older gap analysis at the end of `inc/Kodestandard.txt` predates these.
