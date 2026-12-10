# PFA Laravel screenshots

Screenshots from PFA Laravel based on 0.1.0-beta.12 using the optional modern interface and example accounts and domains. See the [installation and upgrade guide](../../INSTALL.md) for setup instructions.

## Setup

### Before configuring the setup password

![Setup password hash generator and environment checks](setup-step1.png)

### After configuring the setup password

![Setup tools for database updates, integrity checks, and global administrator creation](setup-step2.png)

## Administration

### Sign in

![Administrator sign-in screen](admin-login.png)

### Dashboard

![Administrator dashboard with global search and shortcuts](admin-welcome.png)

### Administrators

![Administrator list with assigned domains and MFA status](admin-list.png)

### Domains

![Domain list with a domain search field, account counts, and quotas](admin-domain-list.png)

### Mailboxes

![Mailbox list with filters, quotas, SMTP status, and row actions](admin-mailbox-list.png)

### Domain overview

![All tab showing domain aliases, forwards, and mailboxes for example.test](mailboxes-and-forwards-for-domain.png)

### Add a mailbox

![New mailbox form](mailbox-adding.png)

### Add a forward

![New email forward form](create-new-alias.png)

### Add a Fetchmail rule

![Fetchmail rule form with mailbox, connection, and server options](fetchmail-new-config.png)

### Add a DKIM key

![DKIM domain key form before saving](dkim-add-domain-key.png)

### Add a DKIM signing rule

![DKIM signing table entry form](dkim-add-sign-table-entry.png)

### Activity log

![Recent administrative actions for example.test](admin-viewlog-domain.png)

### Broadcast email

![Broadcast email form with domain selection](admin-broadcast-email.png)

## Mailbox portal

### Sign in

![Mailbox sign-in screen](users-login.png)

### Dashboard

![Mailbox dashboard with vacation, forwarding, and security actions](users-welcome.png)

### Forwarding

![Mailbox forwarding form with local delivery enabled](users-edit-mail-forward.png)

### Vacation

![Mailbox automatic reply form](users-enable-vacation-autoresponse.png)

### TOTP setup

![Mailbox form for enrolling an authenticator with an example account](users-enable-totp.png)

### TOTP verification

![Mailbox sign-in verification form for a one-time code](users-totp-challenge.png)

### Password recovery

![Mailbox password recovery request form](users-forgotten-password.png)
