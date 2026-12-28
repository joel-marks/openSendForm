---
title: Test forms locally
description: Send test submissions from a website on your own computer, use Turnstile on localhost, and catch test email with Mailpit.
---

You can try a form on your own computer before you publish your website. This guide covers two situations:

- **Your website is local, openSendForm is on your hosting.** Start with [Allow your local address](#allow-your-local-address).
- **openSendForm itself also runs on your computer.** Read [Catch test email with Mailpit](#catch-test-email-with-mailpit) as well. It explains the **Use test settings** button.

## Allow your local address

openSendForm only accepts submissions from addresses that you list. Only the first part of the web address counts: `http://localhost:5173`, without a page name.

The safest way is a separate form for testing. Then your live form never has to change.

1. Start your website's development server.
2. Open your page in the browser and look at the address bar. Copy everything before the first single `/`, for example `http://localhost:5173`.
3. In the openSendForm admin panel, open **Forms** and press **New form**.
4. Enter a name, such as "Local test", and your own address as **Recipient email**.
5. Paste the address into **Website addresses**.
6. Press **Create form**.
7. Copy the embed code and paste the code into your local page.
8. Reload the page, fill in the form and send it. Use a real email address.

To use an existing form instead, add your local address on a new line and press **Save**. [Remove it](#remove-local-addresses-afterwards) when you are done.

:::note
These are real submissions. The email goes to the form's recipient.
:::

### The address must match exactly

Every part counts: `http` or `https`, the name and the port.

| Website address | Your page | Accepted? |
| --- | --- | --- |
| `http://localhost:5173` | `http://localhost:5173/contact` | Yes |
| `http://localhost:5173` | `http://localhost:3000` | No, another port |
| `http://localhost` | `http://localhost:5173` | No, the port is missing |
| `http://localhost:5173` | `http://127.0.0.1:5173` | No, another name |
| `http://localhost:5173` | `https://localhost:5173` | No, `https` instead of `http` |
| `http://localhost:80` | `http://localhost` | Yes, 80 is the normal port for `http` (and 443 for `https`) |

You can leave out `http://` for `localhost`, `127.0.0.1`, `[::1]` and names that end in `.localhost`: openSendForm adds it when you save. Every other address without a scheme gets `https://`. If your local website uses `https`, type `https://` in front.

There are no wildcards. If you use several ports, add one line for each. Some tools pick a new port when the usual one is busy, so check the address bar if a form suddenly stops working.

## Do not open the file directly

If you double-click an HTML file, the address starts with `file://`. The form does not work there.

A page opened from disk has no web address, so there is nothing to put in the list. Turnstile does not support `file://` pages either.

Use a small web server instead. Many editors have one, such as a "live server" extension. If you have PHP or Python, go to your website's folder in a terminal and run one of these:

```sh
php -S localhost:8000
```

```sh
python3 -m http.server 8000
```

Then open `http://localhost:8000` and add `http://localhost:8000` to the form.

## Turnstile on localhost

Your normal Turnstile keys only work on the hostnames you listed in Cloudflare. For local testing, use Cloudflare's public test keys in your **test form**:

| Field | Always passes | Always fails |
| --- | --- | --- |
| **Site key** | `1x00000000000000000000AA` | `2x00000000000000000000AB` |
| **Secret key** | `1x0000000000000000000000000000000AA` | `2x0000000000000000000000000000000AA` |

Use both keys from the same column. A test key does not work together with a normal key.

:::danger
Never use the test keys in a live form. They let everybody through.
:::

You can also add `localhost` to your widget's hostnames in Cloudflare. Cloudflare advises against this for keys that you use on a live website. If you do it, remove it afterwards.

See [Add Cloudflare Turnstile](/guides/turnstile/) for the rest.

## Remove local addresses afterwards

A local address in a live form lets a page on anybody's own computer use that form. Remove it when you have finished.

1. Open **Forms** and press **Edit** beside the form.
2. Delete the lines with `localhost` or `127.0.0.1` from **Website addresses**.
3. Check that your live website is still in the list.
4. Press **Save** in the bar at the top.

If you made a separate test form, press **Pause** or **Delete** beside it instead.

Also check that your live page has the embed code of the live form, not the test form.

## Catch test email with Mailpit

This part is for people who run openSendForm itself on their own computer, for example to work on its code.

[Mailpit](https://mailpit.axllent.org/) is a small program that catches email instead of delivering it. You read the messages in your browser, and nothing reaches a real person.

1. Install Mailpit and start it.
2. In the openSendForm admin panel, open **System > Email settings**.
3. Press **Use test settings**. It fills in the form for you. You only see this button on a development copy, never on a normal installation.
4. Turn on **Send emails for new submissions**.
5. Press **Save email settings**.
6. Under **Send a test email**, enter any address and press **Send test email**.
7. Open `http://localhost:8025`. The message is there.

Without the button, enter the same values yourself:

| Field | Value |
| --- | --- |
| **Username** and **Password** | leave blank |
| **SMTP host** | `localhost` |
| **Encryption** | None |
| **Port** | `1025` |
| **From address** | any address, such as `noreply@example.test` |

:::caution
Do not use these settings on your hosting. Your forms would accept messages, but no email would be sent.
:::

## Troubleshooting

**"This form is not available right now", or "This form cannot send right now"**
The form could not connect. On local addresses the message goes on: "This form is not connected. Add http://localhost:5173 to Website addresses in openSendForm." Add exactly that address to the form, then press **Try again**.

If the address is already in the list, open the developer tools, look at the **Network** tab and find the request that ends in `/token`. The console has a line that starts with `openSendForm:` and names the problem.

**"We could not confirm that your message was sent"**
The message left, but no answer came back. Check **Submissions** before you send it again.

**"This form needs JavaScript."**
The script part of the embed code is missing or blocked. Paste the whole code again.

**"Origin is not allowed for this form."**
The same problem. Check the port, and `localhost` against `127.0.0.1`.

**"A website address must not contain a page name"**
Remove the page name. Use `http://localhost:5173`, not `http://localhost:5173/contact`.

**It says "Message sent", but no email arrives.**
- Look under **Submissions** in the admin panel. If the message is listed there, check your settings under **System > Email settings**.

**"The email domain cannot receive mail."**
openSendForm checks the address in the `email` field. Use a real one, not a made-up domain.

**It worked, and then it stopped.**
By default, one visitor can send five messages per minute, and one form accepts 60 per hour. Wait and try again.
