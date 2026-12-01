# Hook examples

Copy the example that matches your mail backend to a path controlled by the
installation administrator. Set the corresponding command in
the local PostfixAdmin configuration. An empty command disables the hook.

| Configuration option | Bundled examples |
| --- | --- |
| mailbox_postcreation_script | [Maildir](postfixadmin-mailbox-postcreation.sh), [Cyrus](cyrus/cyrus-mailbox-postcreation.pl) |
| mailbox_postedit_script | [Cyrus](cyrus/cyrus-mailbox-postedit.pl) |
| mailbox_postdeletion_script | [Maildir](postfixadmin-mailbox-postdeletion.sh), [Cyrus](cyrus/cyrus-mailbox-postdelete.pl) |
| mailbox_postpassword_script | [Dovecot mail-crypt](postfixadmin-mailbox-postpassword.sh) |
| domain_postcreation_script | [Rspamd DKIM](postfixadmin-rspamd-dkim-postcreation.sh) |
| domain_postedit_script | Installation-specific command |
| domain_postdeletion_script | [Maildir](postfixadmin-domain-postdeletion.sh), [Maildir and Rspamd](postfixadmin-domain-postdeletion-with-rspamd.sh), [Rspamd DKIM](postfixadmin-rspamd-dkim-postdeletion.sh) |
| mailbox_post_TOTP_change_secret_script | [Roundcube TOTP sync](sync-roundcubemail-totp.php) |
| mailbox_post_totp_exception_add_script | Installation-specific command |
| mailbox_post_totp_exception_delete_script | Installation-specific command |
| mailbox_postapppassword_script | Installation-specific command |

See the [Rspamd DKIM guide](../../DOCUMENTS/RSPAMD-DKIM-HOOKS.md) for
the service accounts, installation paths, and sudoers rules.

The [sieve/](sieve/) directory contains Dovecot IMAPSieve hooks and their
Rspamd learning commands. Dovecot invokes them on spam or ham events.
See the [Dovecot guide](../../DOCUMENTS/DOVECOT-2.4.md#optional-imapsieve-spam-and-ham-learning).

Existing installations that already copied the scripts can continue using
their installed paths. Update any paths that point directly into this checkout.
