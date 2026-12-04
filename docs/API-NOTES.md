# Sender API and Gravity Forms notes

Everything here was **measured**, not read: live calls to `https://api.sender.net/v2` with
the token configured on pianotree.dev, plus reading the Gravity Forms 3.2.2 source on this
site. Date of the runs: 2026-12-02, re-run 2026-12-03 after the key file moved (§6). PHP 8.5.3
in the container, Gravity Forms 3.2.2.

Two sections matter most: [where the published docs and the live API disagree](#1-where-the-docs-and-the-live-api-disagree)
and [the add-on framework contract](#2-gravity-forms-322-addon-framework-contract). The rest
is operational.

---

## 1. Where the docs and the live API disagree

The documentation is at <https://api.sender.net/>. These are the points where it is wrong,
incomplete, or where the only way to know was to send the request.

| # | Docs say | Live API does | Consequence here |
| --- | --- | --- | --- |
| 1 | `GET /fields` returns the account's **custom** fields | It returns **every** column, built-ins included. Email and Phone come back with `id: null`; First name and Last name have real IDs and `created` dates from 2022. Every built-in row carries `default: true`, a custom field carries `default: false`. | The custom-field rows on the feed screen are filtered on `! default && id` — not on "is it in the list". |
| 2 | The write key for a custom field is not documented as retrievable | `GET /fields` returns it as **`name`**: `{"title":"Probe 261202051014", "name":"{{probe_261202051014}}", …}`. Built-ins likewise (`{{email}}`, `{{phone}}`, `{{firstname}}`, `{{lastname}}`). | `GFSender_Mapping::field_key()` prefers `name` and only falls back to the title-derived slug. The derivation rule (below) was measured against the same rows and agrees for every title tested, so it survives a row arriving without `name`. |
| 3 | Unknown keys in `fields` are a validation error | **Accepted with HTTP 200 and dropped silently.** Sent `{{zz_smoke_bogus_…}}` with a value; the response was a success and the read-back contained neither the column nor the value. | A 200 is never treated as proof. `verify_after_write` reads the subscriber back and diffs every mapped label; a lost mapping surfaces as `partial` with the field named. |
| 4 | `POST /subscribers` **adds** a subscriber | It is an **idempotent upsert keyed on email**: same `id` back, `created` preserved, values overwritten. | Re-submissions update rather than duplicate. Nothing needs a "does this subscriber exist" pre-check. |
| 5 | Group handling is not described on the subscribe endpoint | `groups` is **additive** — joining one group never removes existing membership. | The feed UI says so explicitly, and the add-on never claims to make Sender's list match the form. Unsubscribing or moving between groups is out of scope. |
| 6 | `trigger_automation` undocumented on the main page, present on the endpoint page | A top-level boolean, **documented to default to `true`**; `false` suppresses automations. | It is a radio with an explicit Yes/No, not a checkbox, and an absent stored value means `true` — "never configured" must not quietly mean "off". |
| 7 | Pagination not mentioned on the list endpoints | `GET /groups`, `/fields` and `/subscribers` default to 10 rows per page with `meta.last_page`. | `GFSender_Api::paginate()` walks every page (capped at 25) before anything is cached or rendered into a dropdown. |
| 8 | Errors are a `message` | Four shapes are in use: a non-2xx with `{"message": …}`; **HTTP 200 with `{"success": false, "message": …}`**; a Laravel-style `{"errors": {field: [msgs]}}`; and routing failures `{"code":"ROUTE_NOT_FOUND","message":"The route DELETE … was not found"}`. `message` itself may be a string, an object `{text: …}` or a field map. | `GFSender_Api::is_failure()` + `flatten_message()` normalise all of them into one `WP_Error`. `success: false` on a 200 is treated as a failure. |
| 9 | Phone is an input format | Whatever is sent comes back **reformatted for display**: sent `+61412345678`, read back `+61 412 345 678`. | Every comparison — verification and the tests — compares phone by digits. |
| 10 | Deleting a subscriber is a single-resource call | There is **no** `DELETE /subscribers/{id}` and no `DELETE /subscribers/{email}`; both are `404 ROUTE_NOT_FOUND`. The documented bulk form is the only one: `DELETE /subscribers` with `{"subscribers": ["a@b.c"]}`. | `delete_subscribers()` takes an array and sends a JSON body, which is why it goes through `request()` rather than `wp_remote_delete()`. |
| 11 | — (not documented) | That deletion is **asynchronous**: `200 {"message":"Subscribers are being deleted","delete_instance":"…"}`, and the subscriber is still readable for several seconds afterwards. | The feed-test note says "queued for deletion", and `bin/smoke.php` polls the read-back until it 404s instead of assuming instant removal. |
| 12 | — (not documented) | `DELETE /subscribers/groups/{id}` **also needs a JSON body** (`{"subscribers":[…]}`); removing a subscriber from a group is not a bare path call. | Same: `remove_from_group()` builds the body itself. |
| 13 | — (not documented) | `GET /subscribers/{email}` answers `404 {"message":"subscriber not found","success":false}` — a normal way to ask "does this exist". | Used as the existence probe in the tests. |
| 14 | Email must be valid | **Any syntactically plausible address is accepted** — `…@example.com` subscribed without complaint. | Address validation is entirely this add-on's job: `is_email()` before the request, and the submission is recorded as an error rather than sent. |

### The measured key-derivation rule

For the fallback path (`derive_key()`), applied to the field titles Sender accepted:

lower-case → transliterate (`Ü` → `ue`, `ß` → `ss`, …) → every run of characters outside
`[a-z0-9.]` becomes `_` → collapse repeated `_` → trim `_` from both ends → wrap in
`{{…}}`. Dots are preserved. Parentheses become underscores. `iconv` is locale-pinned to
`C` around the transliteration, because a server locale change would otherwise alter a
stored mapping.

## 2. Gravity Forms 3.2.2 add-on framework contract

The parts that are easy to get wrong, each verified against the plugin's source on this site.

- **There is no `GFAddOnV2`/`GFFeedAddon` V2 here** — the legacy `GFFeedAddOn` is the only
  feed contract available in 3.2.2.
- **There is no `GFAPI::add_addon()`.** Registration is:

  ```php
  add_action( 'gform_loaded', array( 'GFSender_Bootstrap', 'load' ), 5 );
  // load():
  GFForms::include_addon_framework();
  GFForms::include_feed_addon_framework();
  GFAddOn::register( 'GFSender' );
  ```

  `GFAddOn::get_registered_addons()` instantiates through `$class::get_instance()`, so the
  class has to be required *before* registering, and `get_instance()` must exist.
- **`GFAddOn::add_note( $entry_id, $note, $sub_type = null )` is public.** Declaring a
  private/protected method of the same name on the subclass is a PHP fatal
  (`Access level to GFSender::add_note() must be public`). Notes are attributed to the
  add-on's `_short_title`, which is why it is set to "Sender".
- **Feeds run on the `gform_entry_post_save` filter** (`GFFeedAddOn::init()`), which
  `GFAPI::add_entry()` does **not** fire — only the front-end submission path does. A CLI or
  test harness must call `$addon->maybe_process_feed( $entry, $form )` (or
  `GFAPI::maybe_process_feeds( $entry, $form, 'sender' )`).
- **`can_process_feed()` remembers which feeds ran for an entry** (processed-feeds entry
  meta), so calling `maybe_process_feed()` twice for one entry is a no-op the second time.
  The entry-detail **Resend** therefore calls `process_feed()` directly.
- **`is_active` is a column** on `{prefix}gf_addon_feed`, set by
  `insert_feed( $form_id, $is_active, $meta )` and toggled by the feed list. It is not a
  setting and must not be put in the settings fields.
- **Settings `choices` must be rows**: `array( array( 'value' => …, 'label' => … ) )`. A
  keyed `value => label` map is a PHP 8 fatal inside `Select::get_options()`. GF core always
  uses the row shape (`get_numeric_choices()`).
- `Settings\Fields\Base` is `#[\AllowDynamicProperties]`, so extra keys such as
  `show_in_feed_list` are harmless; `get_value()` honours `default_value`.
- **A radio beats a checkbox for feed booleans.** An unchecked GF checkbox posts nothing,
  which is indistinguishable from "the option was never configured".
- `gform_entry_info` (the entry detail panel) renders **outside any `<form>`**, and
  `feed_edit_page()`'s settings renderer closes `<form id="gform-settings">` before the
  subclass output runs. Any button the add-on adds needs a `<form method="post">` of its
  own — a `form="gform-settings"` attribute points at a form that is already closed.
- Feed conditional logic is stored as `feed_condition_conditional_logic` (boolean) plus
  `feed_condition_conditional_logic_object.conditionalLogic` (`ruleType`, `logicType`,
  `rules[]` of `fieldId`/`operator`/`value`), evaluated by
  `GFCommon::evaluate_conditional_logic()`.
- Encryption: `GFCommon::openssl_encrypt()` / `openssl_decrypt()` are available; the
  `GF_ENCRYPTION_KEY` constant is **not** defined on this site, so it cannot be relied on.

## 3. Locked design decisions

| Decision | Why |
| --- | --- |
| **Upsert**, never "create or fail" | The endpoint is an upsert anyway (#4). Re-submissions and corrections update the same subscriber, and no existence pre-check is needed. |
| **Built-in columns are baked in and not editable** | The user's explicit requirement. Email/First name/Last name/Phone are addressed by fixed top-level parameters and Sender's own rows have `default: true` with (for Email/Phone) no usable ID — there is nothing meaningful for a user to change. |
| **Custom-field rows keyed by Sender field ID** | IDs survive a rename; the `{{key}}` does not necessarily. A renamed field keeps its mapping, and `field_key()` picks up the new key from the refreshed catalogue. |
| **Standard GF rows for the mapping UI**, not a drag-drop matrix | Native `field_select` settings, native validation and native per-type field filtering; no bespoke JS to maintain. |
| **Read-back verification, on by default and per-feed optional** | Silent dropping (#3) makes a 200 meaningless. The extra call is opt-out for high-volume forms. |
| **"Test this feed" button + live smoke script** | A mapping that is accepted but does nothing is invisible in the UI, so it has to be provable against the live account without submitting through a public form. |
| **Never touch GF form 7 (`/contact/`)** | It is a live Gravity Forms 7 enquiry form styled from a global class; verification runs on throwaway forms that are deleted again. |
| Catalogue cached in transients for 10 minutes, with an explicit refresh | Two API round-trips on every feed screen render is not worth it, but a stale list would hide a group the user just created. A failed refresh falls back to the stale catalogue rather than showing empty dropdowns. |
| Empty GF values are **not** sent | Sending `""` overwrites a column that already has data. Opt in with `gform_sender_send_empty_values`. |
| Phone normalisation failures are skipped, not errors | A visitor typing `0412 345 678` on a form without a country configured should still become a subscriber; the note says the phone was not sent. |

## 4. Running the scripts

Through wp-cli from the WordPress docroot — the script path is relative to the current
directory, and arguments are positional:

```
wp eval-file wp-content/plugins/gravityforms-sender/bin/smoke.php [group=<id>] [cleanup-only]
wp eval-file wp-content/plugins/gravityforms-sender/bin/e2e.php [group=<id>] [keep]
wp eval-file wp-content/plugins/gravityforms-sender/bin/configure.php [env=<path>] [print]
```

Gotchas that will bite again:

- **`wp eval-file` defines only `$args`.** `$assoc_args` is *never* set, and unknown
  `--flags` are rejected before the file runs (`Error: Parameter errors: unknown
  --cleanup-only parameter`). Options are therefore positional: `name` or `name=value`.
  Verified by probing a script that dumps both variables.
- `--env-file` is a **wp-cli global** (it loads a dotenv for wp-cli itself) and is not
  forwarded to the script.
- **`WP_CLI::set_exit_status()` does not exist.** Use `WP_CLI::error( $message )`, which
  prints and halts with status 1; the scripts wrap it in a `*_bail()` helper that falls back
  to `exit( 1 )` when wp-cli is absent.
- If the site is only reachable through a container wrapper rather than a host `wp` (a
  `docker exec -i` shim), stdout arrives with CR and ANSI noise and chained `&&` commands
  misbehave. Redirect to a file and clean it:
  `tr -d '\000' < raw | sed -e 's/\x1b\[[0-9;]*[a-zA-Z]//g' | tr '\r' '\n'`.
- **There is no `wp form` command** on this install; use `GFAPI::get_forms()`.
- The entry-notes table is `{prefix}gf_entry_notes` and its column is **`value`**, not
  `comment`: `(id, entry_id, user_name, user_id, date_created, value, note_type, sub_type)`.
- `configure.php` needs no `env=` any more; it defaults to `dirname( untrailingslashit(
  ABSPATH ) ) . '/.env.sender'`, which is the site workspace rather than the plugin directory
  ([see above](#6-the-api-key-file)).

## 5. Verification runs (2026-12-02)

`bin/smoke.php` — 17 checks, all passing: group/field catalogues, custom-field creation,
`name` vs derived-key agreement, upsert, read-back of a custom column, first/last name as
top-level params, group membership, the silent-drop trap, idempotency (`created` preserved),
group removal, bulk delete and the asynchronous-removal poll.

`bin/e2e.php` — 25 checks, all passing, against throwaway form ids 8/9/10 and feed ids
1/2/3 (all deleted again):

- an unticked consent box stops the feed, and leaves **no** delivery record;
- a ticked one records `success` with the subscriber ID and group;
- the Name field splits into `firstname`/`lastname`; `0412 345 678` + `AU` becomes
  `+61 412 345 678` in Sender; the number field lands in the custom column; the group
  membership is there; the read-back diff finds no mismatch;
- the entry gets the audit note; an invalid email is rejected **before** the API call and
  the reason appears on the entry;
- a resubmission for the same address updates the **same** subscriber id;
- the entry-detail resend re-runs the push and adds a note;
- the feed-test button path reports every mapped row as written.

Afterwards the site was confirmed clean: `GFAPI::get_forms()` returns only form 7
(Enquiry, 0 entries), `{prefix}gf_addon_feed` has 0 `sender` rows, 0 `gfsender_feed_%`
entry-meta rows, 0 `Sender:%` notes, and the Sender account has no `gfsender-smoke-*` or
`gfsender-e2e-*` subscribers and no `Smoke *`/`E2E *`/`Probe *` custom fields.

## 6. The API key file

`SENDER_API_KEY` originally sat in `html/wp-content/plugins/gravityforms-sender/.env`, i.e.
**inside the docroot**. Checked rather than assumed: `GET /wp-content/plugins/gravityforms-sender/.env`
returned **HTTP 200, all 1015 bytes, token included**. `.gitignore` kept it out of version
control and does nothing about the web server.

It now lives one level above the docroot — `sites/pianotree.dev/.env.sender` on the host,
`/var/www/vhosts/pianotree.dev/.env.sender` in the container, mode 600. The whole site
workspace is mounted, but only `html/` is served, so `wp eval-file` can still read it. The
add-on never touches it at runtime: the token is stored encrypted in
`gravityformsaddon_sender_settings`, which is what makes the move free.

Verified after the move: the old URL returns **404**; `bin/configure.php` with no `env=` still
resolves the file and reports `saved — token configured, 1000 chars, round-trips through
decrypt`; `bin/smoke.php` passes 17/17. The path is anchored on `ABSPATH` rather than on the
plugin directory, so it resolves the same way from a container (`/var/www/vhosts/<site>/`)
and from a host checkout (`sites/<site>/`).

One note on mode 600: on this host the seeding CLI process runs as uid 0 (the container's
`--user ubuntu` does not survive into `wp eval`), so it can read the file. A deploy that runs
wp-cli as an unprivileged user will need the file owned by that user, or `env=<path>` pointing
somewhere it can read — the add-on itself never needs it.

This host is not reachable from the public internet, so the token was never exposed beyond
this machine and has **not** been rotated. Two things for whoever deploys:

- supply the key on the target environment (the settings screen, or `configure.php env=<path>`)
  and do **not** put the file under a docroot there;
- if this workspace is ever served before the key is replaced, treat it as exposed and rotate
  it under Sender → Settings → API access tokens.

`sites/pianotree.dev/.env.sender` is ignored by the parent `websites` repo (rule added beside
`sites/*/.db_pass`); the plugin's own `.gitignore` covers `.env` and `.env.*` so the file
cannot silently reappear next to the plugin.
