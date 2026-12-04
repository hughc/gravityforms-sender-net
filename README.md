# Gravity Forms Sender Add-On

Pushes Gravity Forms submissions into a [Sender](https://www.sender.net/) (sender.net)
account: one or more feeds per form, each feed targeting one Sender group with its own
field mapping, and a per-entry delivery record so you can audit what actually reached
Sender.

Gravity Forms is a hard dependency. The add-on registers itself as a legacy
`GFFeedAddOn`, so it appears under **Forms → Settings → Sender** for the account and
under each form's **Settings → Sender** for feeds.

## Requirements

| | |
| --- | --- |
| WordPress | 6.5+ |
| Gravity Forms | 2.9.4+ (developed and verified against 3.2.2) |
| PHP | 7.4+ — `openssl` is used to encrypt the API token at rest; without it the token is stored as entered and the settings screen says so |
| Sender | an API access token from your Sender account, under **Settings → API access tokens** |

## Install

1. Drop this folder into `wp-content/plugins/` and activate it. Activation fails with a
   message if Gravity Forms is not active.
2. Go to **Forms → Settings → Sender**, paste the API token, save. The status block runs
   a live connection test and reports how many groups, fields and custom fields the
   account exposes.
3. Open your form, **Settings → Sender → Add New**, map the fields, save.

Installed from GitHub, the add-on updates itself through [Git Updater](https://git-updater.com/),
which reads the `GitHub Plugin URI` / `Primary Branch` headers in `gravityforms-sender.php` and
tracks `master`. Copied in as a plain folder, it simply stays where you put it.

The token is write-only: it is stored encrypted in the `gravityformsaddon_sender_settings`
option and the settings field renders a placeholder instead of the value. Leaving the field
blank and saving keeps the stored token.

## Feeds

A form can have any number of feeds — one Sender group each. Feeds are listed per form with
their group, mapped email field and conditions, and can be duplicated, toggled active or
deleted from that list.

### Mapping rows

The four Sender columns that the API addresses with top-level request parameters are
**baked into the feed form as fixed rows**. They are not editable targets: there is no way
to add, rename or remove them, because the API would not accept anything else.

| Row | Sender target | GF fields offered |
| --- | --- | --- |
| Email address | `email` (required) | `email` |
| First name | `firstname` | `name`, `text` |
| Last name | `lastname` | `name`, `text` |
| Phone number | `phone` | `phone`, `text` |

Selecting a whole **Name** field for first or last name reads the matching input
(`.2` / `.3`) rather than the concatenated full name.

Every **custom field** defined in the Sender account gets its own row below those four,
labelled with the Sender field title and its type, with the write key
(`{{field_slug}}`) shown underneath. Rows are generated from the live catalogue and keyed by
the Sender field **ID**, so renaming a field in Sender does not silently break an existing
mapping — the ID stays put, and the key travels with it.

Only the email row is required. A mapped field that is left empty is simply not sent.

### Other feed settings

| Setting | Effect |
| --- | --- |
| Target Sender group | Required. Subscribers are added to it; **existing group memberships are never removed**, because `POST /subscribers` is an additive upsert. |
| Phone country code | Two-letter code used to give a local-format phone number its country code (`0412 345 678` + `AU` → `+61412345678`). A number that already starts with `+`/`00` is used as entered. Anything that cannot be normalised is skipped with a note rather than failing the submission. |
| Trigger automations | Sends `trigger_automation`. Defaults to **yes**, matching Sender's own documented default. |
| Verify the write | Defaults to **yes**: after each write the subscriber is read back and every mapped value is compared. Sender answers `200 success` for field keys it does not recognise, so this is the only way to notice a mapping that silently does nothing. Costs one extra API call per submission. |
| Conditional logic | Standard GF feed condition — e.g. *only send when the consent checkbox is ticked*. When the condition is not met the feed does not run at all and nothing is recorded against the entry. |

### Feed tools

Under the feed form:

- **Refresh groups & fields from Sender** — the two catalogues are cached in transients for
  10 minutes; this clears them so new groups and custom fields appear immediately.
- **Test this feed** — writes a throwaway subscriber to the target group using synthetic
  values, reads it back, prints a sent / in-Sender / result table for every mapped field,
  then deletes the test subscriber. It uses the **saved** feed, so save first if you have
  just changed a mapping. Deletion is asynchronous in Sender, so the subscriber disappears
  shortly after rather than instantly.

## What happens on submission

Feeds run on Gravity Forms' own `gform_entry_post_save` hook, after notifications. Spam
entries are skipped by the framework. For each active feed whose condition is met:

1. The payload is built from the mapping, values coerced to the Sender field type
   (`number`, `datetime`, `phone`, `text`) and empty values dropped so they cannot blank a
   column that already has data.
2. `POST /subscribers` upserts the subscriber and adds the feed's group.
3. If *Verify the write* is on, the subscriber is read back and diffed against what was
   sent.
4. The outcome is stored against the entry as `gform_entry_meta`
   (`gfsender_feed_<feed id>` → status, subscriber ID, group, time, any fields that did not
   land, any fields skipped and why) and a note is added to the entry's note feed:

   > Sender: subscriber `r9G3l94` added to "Test group". Not stored in Sender: Phone.

On the entry detail screen the **Sender** panel lists each feed with a
`success` / `partial` / `error` badge, the subscriber ID, the group and the error text, and a
**Resend** button for any feed that did not succeed. Resending re-runs the mapping for that
entry only.

Failures are also written to the Gravity Forms log (`GFLog`) under the `sender` context.

## Filters

| Hook | Purpose |
| --- | --- |
| `gform_sender_subscriber_payload` | Final edit of the `POST /subscribers` body (gets `$payload`, `$feed`, `$form`, `$entry`). |
| `gform_sender_derive_key` | Override the `{{key}}` derived from a Sender field title, for a title the rule does not reproduce. Only consulted when the API row carries no `name`. |
| `gform_sender_send_empty_values` | Default `false`. When true, an empty GF value is sent and clears the Sender column. |
| `gform_sender_coerce_number` | Adjust numeric coercion. |
| `gform_sender_datetime_format` | Format used for Sender `datetime` fields. Default `Y-m-d H:i:s`. |
| `gform_sender_calling_codes` | Country-code table used when normalising local phone numbers. Ships with AU, NZ, GB, IE, US, CA, DE, FR, NL, SG, JP. |
| `gform_sender_api_request_args` | Transport args for every API call (timeout, ssl, proxies). |
| `gform_sender_before_request` | Fires before each request with the URL, method and payload. |

## Limits, on purpose

- One target group per feed. Two groups means two feeds — which also gives each its own
  conditions and audit record.
- The add-on only writes subscribers. It never deletes or unsubscribes them, never creates
  groups or custom fields, and never removes a subscriber from a group. Deleting an entry in
  WordPress does not delete the subscriber in Sender.
- Group membership is additive; the add-on cannot make Sender's list match the form.
- A phone number from a country that is not in the calling-code table and that has no `+`
  prefix is skipped, not rejected.
- Sender's built-in columns are addressed as top-level parameters. There is no mapping row
  for them beyond the four baked-in ones.

## Uninstall

`uninstall.php` deletes the encrypted settings row, every feed's delivery records
(`gfsender_*` entry meta) and the cached catalogues. Feeds themselves live in Gravity Forms'
feed table and are removed with the form. Nothing is written back to Sender, so subscriber
data stays in your Sender account until you delete it there.

## Development

```
bin/smoke.php   live API contract: catalogues, field creation, upsert, read-back,
                silent-drop behaviour, idempotency, cleanup
bin/e2e.php     the add-on itself: throwaway GF form + feed, entries through
                maybe_process_feed(), audit record, notes, resend, feed test path, cleanup
bin/configure.php  seed the token from a KEY=VALUE file, or print its masked status
```

Both test scripts create and then remove live data in the configured Sender account, and
neither touches the site's real forms. Run them through wp-cli from the WordPress docroot —
the script path is relative to the current directory; arguments are positional:

```
wp eval-file wp-content/plugins/gravityforms-sender/bin/e2e.php group=<id>
```

`bin/configure.php` looks for the key at `<site-workspace>/.env.sender`, one level above the
WordPress docroot — a file inside `html/` is served over HTTP, and `.gitignore` does nothing
about that. The add-on never reads the file at runtime (the token lives encrypted in the plugin
settings), so it can be deleted as soon as it has been seeded; re-running the script without
arguments re-seeds from it and confirms the value still round-trips through decryption.

Measured API behaviour, including where the published documentation is wrong, is recorded in
[`docs/API-NOTES.md`](docs/API-NOTES.md).
