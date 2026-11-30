# Account field definitions

Use the shared AccountField::define() API from configuration hooks to define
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
| `$options`          | array | Options for `enum`/`list` types                                                                                        |
| `$not_in_db`        | int | 1 - not in db, 0 - in db. (LEGACY: named array for additional options to this function)                                |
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

## Compatibility

Existing configuration calls to PFAHandler::pacol() are accepted during the
transition. Replace them with App\Support\Pfa\AccountField::define() using the
same arguments. The compatibility adapter provides only the field definition
function. Extensions that subclassed the old base class must move to
operations of their own. Existing script hooks and field hook keys continue
to be supported.
