---
title: Reinstall openSendForm
description: Run the openSendForm setup again, what to back up first, and what happens to your forms.
---

After setup, the installer locks itself so that a visitor cannot run it again. To reinstall, you remove that lock and go through the setup pages once more.

## Do you need to reinstall?

Often there is a quicker way.

| What you want | What to do |
| --- | --- |
| Get a newer version | [Upgrade instead](#upgrade-instead) |
| Change the email settings | Go to **System > Email settings** in the admin panel |
| Get back in after losing your password | [Create a new admin](#you-are-locked-out) |
| Run setup again but keep your forms | [Reinstall and keep your forms](#reinstall-and-keep-your-forms) |
| Start again with nothing | [Start from scratch](#start-from-scratch) |

### Upgrade instead

An upgrade keeps your settings, forms and submissions. From version 0.4.0:

1. Sign in to the admin panel.
2. Open **System > Upgrade**. Before version 0.11.0, it is **Status > Upgrade**.
3. Follow the steps on the page.

For older versions, see [Upgrading by hand](https://github.com/joel-marks/openSendForm#upgrading-by-hand) in the README.

### You are locked out

You can create a new admin from the command line. Open **Terminal** in cPanel, go to the folder that contains `bin` and `public`, and run this with your own details:

```sh
php bin/osf admin:create --email=you@example.com --name="Your Name"
```

Use an email address that no admin has yet. The command asks you for a password.

## Before you start: back up var

Everything that belongs to you is in the `var` folder: your settings, your forms and any messages that are not delivered yet.

1. Open **File Manager** in cPanel.
2. Go to the folder that contains `bin`, `public` and `var`.
3. Select `var` and compress it to a zip file.
4. Download the zip file to your computer.
5. Delete the zip file from the server.

:::caution
The backup contains your email password and can contain messages from visitors. Keep it somewhere private, and delete it when you no longer need it.
:::

To undo a reinstall, put the contents of the backup back into `var`.

## What is kept and what is lost

| | Keep your forms | Start from scratch |
| --- | --- | --- |
| Forms and form keys | Kept | Lost |
| Snippets on your websites | Keep working | Stop working |
| Turnstile keys | Kept | Lost |
| The list of submissions, and messages not delivered yet | Kept | Lost |
| Admin accounts | Kept | Lost |
| Email settings | Enter them again | Enter them again |
| Lines you added to `var/config.php` | Lost | Lost |

A **form key** is the public code in your snippet that says which form it belongs to. It is stored in the database. If the database stays, your snippets stay valid.

:::danger[While the installer is open]
From the moment you remove the lock until you finish, **anyone who visits the address can run the setup**, and your forms do not accept submissions. Have your details ready, pick a quiet time and finish in one go.
:::

Have these ready:

- a name, email address and password for the admin account
- your mailbox's SMTP host, port, username and password

## Reinstall and keep your forms

This is for an installation that uses the built-in database (SQLite).

1. [Back up `var`](#before-you-start-back-up-var).
2. In File Manager, open the `var` folder and delete **`install.lock`**. Leave everything else.
3. Visit your openSendForm address, using `https://`. You see the first setup page. Press **Get started**.
4. On **Hosting check**, press **Continue**.
5. On the database page, leave **Built-in database (SQLite)** selected and press **Test and continue**. Your existing database is found and used.
6. Create an administrator with an **email address that no admin has yet**. Your earlier admin accounts still exist.
7. Enter your email settings and press **Save and continue**.
8. On the scheduled tasks page, press **I've set these up** if your cron jobs are already in cPanel. They still work if the folder has not moved.
9. On **Bot protection**, press **Finish setup**, then **Go to your dashboard**.
10. Sign in and open **Forms**. Check that your forms are there.
11. Send a test message from one of your websites.

If you do not want the extra admin account, sign in with your earlier one and delete the new one under **Admins**.

## Start from scratch

:::danger
This permanently deletes your forms, submissions and admin accounts. Every snippet on every website stops working until you replace it.
:::

1. [Back up `var`](#before-you-start-back-up-var).
2. In File Manager, delete these files:
   - `var/data/opensendform.sqlite`
   - any file in `var/data` whose name starts with `opensendform.sqlite-`
   - `var/config.php`
   - `var/install.lock`
3. Visit your openSendForm address and go through the setup pages.
4. Create your forms again. Each one gets a **new form key**.
5. On each form's page, copy the code under **Add this form to your website**, and replace the old snippet on your website.

Keep the `var` and `var/data` folders themselves, and the `.htaccess` file in `var`. That file helps to keep your data private.

Old copies of your database may remain in `var/backups`. Delete them too: they can contain messages.

## Troubleshooting

**The setup page does not appear, and I see an error page or the sign-in page.**
The lock is still there. Check that you deleted `install.lock` in the right `var` folder: the one beside `bin` and `public`.

**"An administrator with that email address already exists."**
You kept the database, so your old admins are still in it. Use another email address.

**My forms are gone after setup.**
Setup started with a new database. Put your backup of `var` back.

**A website says "Unknown or inactive form."**
Its snippet has a form key that this installation does not have. Copy the embed code again from the form's page.

**No email arrives after reinstalling.**
Setup clears the email settings. Open **System > Email settings**, check them, make sure **Send emails for new submissions** is on, and press **Send test email**.
