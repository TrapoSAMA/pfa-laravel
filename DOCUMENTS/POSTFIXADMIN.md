# Accounts and permissions in PFA Laravel

| Account | Scope | Typical tasks |
| --- | --- | --- |
| Global administrator (superadmin) | All domains | Create domains, assign administrators and manage mailboxes |
| Domain administrator | Assigned domains | Manage mailboxes and aliases within those domains |
| Mailbox user | Own account | Change a password, edit forwarding or set an out-of-office reply |

Available actions depend on local configuration. Both administrator roles use `/login.php`.

## Delegate a domain

1. [Create the first global administrator](SUPERADMIN.md) during setup.
2. Sign in and create or select the domain.
3. Create an administrator with global access disabled. Assign only the required domains.
4. Sign in with the new account and check the domain list before making changes.

Deleting a domain can interrupt mail delivery. Back up the database and review
[mailbox deletion hooks](FAQ.md) before removing accounts.
