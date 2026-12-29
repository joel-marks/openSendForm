---
title: Add Cloudflare Turnstile
description: Create a Turnstile widget in Cloudflare, add its keys to an openSendForm form, and check that it works.
---

Turnstile is a free service from Cloudflare that checks whether a visitor is a person. Most visitors only see a small box that ticks itself.

**You do not have to use it.** openSendForm already has a hidden trap field, signed tokens and rate limits. Add Turnstile if spam still gets through.

You turn it on for one form at a time. There is nothing to fill in during setup.

## Before you start

You need:

- a Cloudflare account (the free plan is enough, and your website does not have to use Cloudflare)
- a form in openSendForm that already works
- the current embed code on your website, including its script
- PHP's `curl` extension on your hosting, which nearly every host has. **System > Environment** shows it

Turnstile needs JavaScript. A visitor without JavaScript cannot send a form that uses it, even if **Allow submissions without JavaScript** is on.

## 1. Create a widget in Cloudflare

1. Sign in to the [Cloudflare dashboard](https://dash.cloudflare.com/) and go to **Turnstile**.
2. Select **Add widget**.
3. Enter a **Widget name**. Only you see it.
4. If you are asked for a **Region**, choose **Rest of World**, unless you have arranged Turnstile for China with Cloudflare.
5. Under **Hostname management**, add your website. See [which hostnames to add](#which-hostnames-to-add).
6. For **Widget mode**, choose **Managed**. Cloudflare recommends it.
7. Leave **Pre-clearance support** off. openSendForm does not use it.
8. Select **Create**.
9. Copy the **site key** and the **secret key**.

The site key is public. The secret key is private: never put it in your website's code.

### Which hostnames to add

Add the website **where the form is shown**. Do not add the address of your openSendForm installation, unless it is the same.

| Your form is on | Add |
| --- | --- |
| `https://example.com/contact` | `example.com` |
| `https://www.example.com` and `https://example.com` | `example.com` |
| only `https://shop.example.com` | `shop.example.com` |

- Leave out `https://`, ports and paths.
- A hostname also covers its subdomains. `example.com` covers `www.example.com`, but not the other way round.
- The free plan allows 10 hostnames per widget.

This list is separate from **Website addresses** in openSendForm. Your website must be in both.

## 2. Add the keys to your form

1. In the openSendForm admin panel, open **Forms**.
2. Press **Edit** beside the form.
3. Turn on **Cloudflare Turnstile**. The fields for the keys appear.
4. Paste the site key into **Site key**.
5. Paste the secret key into **Secret key**.
6. Press **Save** in the bar at the top.

openSendForm asks Cloudflare whether the secret key is right. If it is not, nothing is saved and the page says so. If Cloudflare cannot be reached, the key is saved and you are told that it could not be checked.

The list of forms now shows **on** in the **Turnstile** column.

While Turnstile is on, **Allow submissions without JavaScript** is not available, because Turnstile needs JavaScript.

Turning Turnstile on or off changes the embed code. The bar at the top of the form's page says so, and **What changed** shows what to replace. The old code keeps working, but the new code keeps a place free for the box, so that nothing moves when it appears.

The secret key is never shown again. To keep it when you edit the form later, leave **Secret key** blank.

## 3. Check that it works

1. Open the page with your form, reload it and click in a field. The Turnstile box appears on the left, in one row with the send button. In a narrow form, it is above the button. Before you click there is only a dashed outline that says "Security check starts when you use the form", because nothing is loaded from Cloudflare until the form is used.
2. Fill in the form and send it.
3. Open the email that arrives. Near the end, look for this line:

   ```text
   Spam check: passed (Cloudflare Turnstile)
   ```

If one email arrives without that line, Cloudflare could not be reached at that moment. openSendForm lets messages through then, so that a fault there does not cost you real messages.

If the secret key stops working later, your messages still arrive. The **Dashboard** and the form's page then say **Turnstile is not protecting this form**, and you get one email about it if the [scheduled tasks](/guides/install/#step-7-add-the-scheduled-tasks) are set up.

### Light or dark

The box follows the visitor's device. If your website is always light or always dark, add `data-osf-theme="light"` or `data-osf-theme="dark"` to the `<form>` tag. The box always has square corners.

### If the button should stay where it is

openSendForm moves the send button to the right edge of the form, in one row with the Turnstile box. To keep your own layout, add `data-osf-layout="none"` to the `<form>` tag on your website. The box then appears above the button.

## Turn it off

1. Open the form and turn off **Cloudflare Turnstile**.
2. Press **Save** in the bar at the top.
3. Copy the embed code to your website again. Until you do, the form still works, but shows an empty area where the box was until somebody uses it.

openSendForm keeps both keys, so you can turn Turnstile on again without entering them. To delete the keys, clear **Site key** before you turn it off.

## Troubleshooting

### The widget does not appear

- Check that the **Turnstile** column says **on** in the list of forms.
- Check that the whole embed code is on your page, including the script. You can copy it again on the form's page.
- Your website may have a Content Security Policy that blocks Turnstile. Allow `https://challenges.cloudflare.com` in both `script-src` and `frame-src`.
- An ad blocker or privacy extension may block it. Try another browser.

If the box cannot load, the form says that it is not available or cannot send, and tries again by itself.

### The widget shows an error

Open your browser's developer tools and look in the console for a Turnstile error code.

| Code | Meaning | What to do |
| --- | --- | --- |
| `110200` | The website is not on the widget's list | Add it under **Hostname management** in Cloudflare |
| `110100`, `110110` or `400020` | The site key is wrong | Copy it again from Cloudflare |
| `400070` | The site key is turned off | Check the widget in Cloudflare |
| starts with `300` or `600` | Cloudflare thinks the visitor is a bot | Try again, or try another browser or network |

### "Please complete the security check, then send again."

The form was sent before the check was finished. It waits ten seconds for the check, then asks. Wait for the tick and send again.

### "The Turnstile challenge response is missing."

The widget showed an error, or your website has a form without the embed script. Look at the widget, and see [above](#the-widget-shows-an-error).

### "The Turnstile challenge could not be verified. Please try again."

Cloudflare refused the answer. Each one works once, for five minutes, so try again first. If it keeps happening, check that the site key and secret key are from the same widget.

### "Turnstile needs both a site key and a secret key. Enter both, or turn it off."

Turnstile is on, but one of the two is missing.

### "Cloudflare does not accept this Turnstile secret key, so nothing was saved."

Copy the **secret key** from Cloudflare again. The site key is a different one.

### "Turnstile is not protecting this form"

Turnstile cannot work with the current settings. The message says why:

- **Cloudflare does not accept the secret key.** It was replaced or deleted in Cloudflare. Copy the current one and save it on the form.
- **The PHP "curl" extension is missing.** Turn it on in cPanel, or ask your host to.

The warning goes away when you save a working key, or with the next message that is checked.

### The emails never have a "Spam check" line

If there is no warning in the admin panel either, your hosting may block outgoing connections to `challenges.cloudflare.com`. Ask your host.

## Testing on your own computer

Cloudflare has special keys for this. See [Turnstile on localhost](/guides/local-testing/#turnstile-on-localhost).

For more about the Cloudflare side, see [Cloudflare's Turnstile documentation](https://developers.cloudflare.com/turnstile/).
