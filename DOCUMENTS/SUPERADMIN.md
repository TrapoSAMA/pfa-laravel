# Create or recover a global administrator

The setup password authorizes maintenance at `/setup.php`. Each administrator
has a separate password for `/login.php`. Use HTTPS for both pages.

## Configure the setup password

1. Open `/setup.php`. When no setup hash is configured, enter a new password twice
   and select **Generate setup_password hash**.
2. Save the generated hash in `pfa-config/config.local.php`. Replace the entire
   placeholder and keep the single quotes.

   ```php
   $CONF['setup_password'] = 'PASTE_GENERATED_HASH_HERE';
   ```

3. Reload Setup. If the database needs an update, follow the
   [upgrade guide](UPGRADE.md) before creating an account.

If you lost the setup password, an authorized server operator can temporarily
remove the local hash override to expose the generator again. Restrict access
to Setup during recovery and install the replacement hash immediately.

## Add a global administrator

1. Under **Add a global administrator**, enter the setup password, an unused
   administrator email address and a unique account password twice.
2. Select **Add administrator** and check for **Administrator created.**
3. Sign in at `/login.php` with the new account. For routine administration,
   [delegate access to specific domains](POSTFIXADMIN.md).

## Recover an existing account

Ask another global administrator to check the username and reset the password.
If none can sign in, create a temporary global administrator as above.
Setup does not list existing usernames. Use the administrator list to locate
the original account, set a fresh password and verify access before removing
the temporary account. For a lost second factor, see [MFA recovery](MFA.md).
