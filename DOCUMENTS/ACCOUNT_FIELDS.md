# Account field definitions

Use the shared `AccountField::define()` API from configuration hooks to define
fields for forms, listings, and exports. See [custom field hooks](CUSTOM_FIELDS.md)
for an example. The application registers its account operations explicitly
and keeps permissions and writes in those shared operations.

## Field definition parameters

| Parameter           | Type | Description                                                                                                            |
|---------------------|------|------------------------------------------------------------------------------------------------------------------------|
| `$allow_editing`    | int | 1 = editable, 0 = read-only                                                                                            |
| `$display_in_form`  | int | 1 = show in edit form, 0 = hide                                                                                        |
| `$display_in_list`  | int | 1 = show in list view, 0 = hide                                                                                        |
| `$type`             | string | Field type (see below)                                                                                                 |
| `$PALANG_label`     | string | Language key for the field label                                                                                       |
| `$PALANG_desc`      | string | Language key for the help/description text                                                                             |
| `$default`          | mixed | Default value                                                                                                          |
| `$options`          | array | Allowed values for enumerated fields or metadata for the form control                                                                                        |
| `$not_in_db`        | int or bool | Set to 1 or true for a field without a backing database column                                |
| `$dont_write_to_db` | int | Do not write field into DB                                                                                             |
| `$select`           | string | Custom SQL expression replacing the column name in SELECT, see e.g. Admin's domain_count definition for example |
| `$extrafrom`        | string | SQL fragment added after FROM (for JOINs)                                                                              |
| `$linkto`           | string | Make the value a link (`%s` replaced with ID)                                                                          |

**Field types:**

| Type | Description |
|------|-------------|
| `text` | Text input |
| `mail` | Email address (treated as text unless the operation validates it) |
| `pass` | Password (hashed via `pacrypt()` before storage) |
| `b64p` | Base64-encoded password |
| `num` | Numeric |
| `bool` | Boolean (converted to database-specific boolean) |
| `enum` | Dropdown from `$options` array |
| `list` | Multi-select list |
| `txta` | Textarea |
| `txtl` | Text, displayed as list in list view |
| `ts` | Timestamp (auto-formatted per locale) |
| `vnum` | Virtual numeric (not stored in DB) |
| `vtxt` | Virtual text (not stored in DB) |
| `quot` | Quota display |
| `totp` | Read-only TOTP action in account edit forms; the operation returns a boolean and the template renders it |

## Upgrading configuration hooks

Before upgrading, search your installation configuration, including
`pfa-config/config.local.php` and any PHP files it includes, for `PFAHandler`
and `pacol`. Replace calls to the removed field builder with
`\App\Support\Pfa\AccountField::define()`.

If a hook passed its field flags as an array immediately after `$options`,
move those entries to named arguments.

```php
$struct['x_note'] = \App\Support\Pfa\AccountField::define(
    1, 1, 0, 'text', 'Note', '',
    not_in_db: 1,
    dont_write_to_db: 1,
);
```

If the upgrade reuses an existing Composer vendor directory, regenerate its
autoload map with `composer dump-autoload -o`. Then check that each custom
field still displays and saves according to its flags.
Field and script hook configuration keys are unchanged.
