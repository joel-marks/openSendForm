---
title: Embed a form
description: Put an openSendForm form on your website, change its fields and look, and know what your visitors see when the connection fails.
---

The embed code puts a form on your website. It has two parts: a plain HTML form, and a script that connects the form to your openSendForm installation.

If an AI tool builds your website, read [Build with AI](/guides/build-with-ai/) as well.

## Before you start

You need:

- openSendForm on your hosting. See [Install on cPanel shared hosting](/guides/install/)
- a form in the admin panel, with your website's address under **Allowed origins (one per line)**
- a way to edit the HTML of your website

## Copy the code

1. In the admin panel, open **Forms** and press **Edit** beside the form.
2. Go to **Embed code** and press **Copy embed code**.
3. Paste the code into the page, where the form should be.
4. Publish the page.

If you select the code by hand, press **I have copied it** afterwards.

Always copy the code from your own admin panel. It contains the address of your installation and the key of your form. The key is public, so it may be in your website's code.

## Change the fields

This is the part you may edit:

```html
<label>Your email
  <input type="email" name="email" required>
</label>
<label>Message
  <textarea name="message" required></textarea>
</label>
```

You can add, remove and reorder fields. You can also change the text on the button.

```html
<label>Phone
  <input type="tel" name="phone">
</label>
<label>Subject
  <select name="subject">
    <option>Question</option>
    <option>Quote</option>
  </select>
</label>
```

- **Give every field a `name`.** It becomes the label in the email: `company_name` is shown as "Company name". A field without a name is not sent.
- **Use `name="email"` for the visitor's email address.** openSendForm checks that address, and your reply goes to it.
- **Use each name once.** Only radio buttons of one group share a name. Give each checkbox its own.
- **Use letters, digits, `_` and `-` in names.** Names that start with `_osf_`, and names with `[]`, do not work.
- **Files cannot be sent.**
- By default, a form can have 50 fields, with up to 10 KB of text in each and 64 KB in total.

### What must stay as it is

- the attributes on the `<form>` tag
- the hidden field `_osf_hp`, a trap for spam robots. If it becomes visible and somebody fills it in, the message is thrown away
- the line "This form needs JavaScript.", which disappears by itself
- `type="submit"` and `disabled` on the button. The script turns the button on
- everything in the `<script>`

## Attributes

These are on the `<form>` tag. The first four are filled in for you.

| Attribute | What it does |
| --- | --- |
| `data-osf-key` | Says which form it is |
| `data-osf-url` | The address of your openSendForm installation |
| `data-osf-embed` | The format of the embed code |
| `data-osf-contact` | The **Contact email** of the form, if you have set one |

You can add these yourself:

| Attribute | What it does |
| --- | --- |
| `data-osf-load="focus"` | Loads nothing until somebody uses the form |
| `data-osf-layout="none"` | Leaves the button in its place when the form uses Turnstile |
| `data-osf-ui="none"` | Shows no messages. You must then show every message yourself, with your own script |

### When the form connects

The form makes no request when the page opens. It connects when the visitor scrolls to within about one screen of it. You do not have to delay the script yourself.

If your privacy page says that nothing loads from other addresses before the visitor acts, use `data-osf-load="focus"`:

```html
<form data-osf-load="focus" data-osf-key="..." data-osf-url="...">
```

## Styling

The form is part of your page, so your own CSS applies to the fields and the button. You can add classes to all of them.

For the parts that openSendForm adds, set these variables in your CSS:

| Variable | What it changes |
| --- | --- |
| `--osf-accent` | The buttons in the "Message sent" box |
| `--osf-on-accent` | The text on those buttons |
| `--osf-error` | Error messages, and the outline of a field with an error |
| `--osf-radius` | Rounded corners |
| `--osf-border` | The border of messages |
| `--osf-surface` | The background of the "Message sent" box |
| `--osf-overlay-bg` | The layer behind that box |

On a dark website, set at least the last two. They are light by default.

```css
form {
  --osf-accent: darkgreen;
  --osf-radius: 0;
}
```

If the form uses Turnstile, the button moves into one row with the Turnstile box. A CSS rule such as `form > button` then no longer applies. Give the button a class instead.

## WordPress and page builders

### WordPress

1. Sign in to WordPress as an administrator. WordPress removes forms from the text of some other users.
2. Open the page and add a **Custom HTML** block.
3. Paste the whole embed code into it, in one piece. If the block has tabs, use **HTML**, also for the script.
4. Publish the page.

In the classic editor, paste the whole code on the **Code** tab. Older versions call it **Text**. Do not paste it on the **Visual** tab.

:::caution[Code from before version 0.7.0]
WordPress breaks the script of older embed code, and the form keeps saying "This form needs JavaScript." Upgrade openSendForm, press **Copy embed code** again and replace the whole code. If you changed the fields, keep them and replace only the script.
:::

### Page builders

Use the element for HTML or custom code, and paste the whole code. Do not use a text element.

### If it does not work

Some plugins and page builders change scripts, for example to combine, delay or shorten them. Then the form keeps saying "This form needs JavaScript."

1. Open the published page and view its source.
2. Find the script. It must be the same as in the admin panel.
3. If it is not, exclude it in the plugin that changes it.

If you cannot exclude it, split the code. Leave the part from `<form` to `</form>` in the page, and put the part from `<script>` to `</script>` in the footer of the website. Many themes have a setting for footer code.

If your website has a Content Security Policy, see [the list of entries](/osf-integration.md) under "Content Security Policy".

## What visitors see

When everything works, the button shows that it is sending. Then a box says **Message sent**. That box only appears when openSendForm has confirmed the message.

If the connection fails, the visitor stays on your website and keeps the text:

| Message | What it means |
| --- | --- |
| "This form is not available right now" | The form could not connect, and nothing was typed yet |
| "This form cannot send right now" | The connection failed while the visitor was typing |
| "Your message has not been sent" | The visitor pressed the button, but the message did not leave |
| "We could not confirm that your message was sent" | The message left, but no answer came back. It may have arrived |

There is a **Try again** button, and the form also tries again by itself. When it gets through, a line says that it is connected again. It never sends a message again unless the visitor asks for it.

If you set a **Contact email** for the form, visitors also get a button to write to you by email. That address is visible in your website's code, so it may attract spam.

## When you need new code

An upgrade of openSendForm does not force you to change your website. Only the settings marked **changes embed code** do:

- **Contact email**
- **Allow submissions without JavaScript**. While that is on, turning Turnstile on or off also counts

The form's page remembers the code you last copied, and tells you where you stand:

| Notice | What to do |
| --- | --- |
| "The embed code on your website is out of date." | Replace the parts that the notice shows. Your own fields can stay |
| "Newer embed code is available. Your current code keeps working." | Nothing, unless you want the improvements or your website runs on WordPress. See [WordPress](#wordpress) |
| "Embed code was improved in version 0.6.0." | Copy the code again. Older code cannot protect visitors when the connection fails |

openSendForm cannot see your website. It only knows what you copied. **Copy AI instructions** counts as well, because it contains the same code.

## Test it

1. Open the published page. Use its web address, not a file on your computer.
2. Check that the button works and that "This form needs JavaScript." is gone.
3. Look at it on a phone too.
4. Send one message with a real email address.
5. Check the inbox, and **Submissions** in the admin panel.

To see what visitors get when the connection fails:

1. Open the page and fill in the form, but do not send it.
2. Turn off your internet connection.
3. Press the button. Your text must stay, with a message beside the button.
4. Turn the connection on again. After a moment, the form says that it is connected again.

To test on your own computer first, see [Test forms locally](/guides/local-testing/).

If it does not work, see [the problems and fixes](/guides/install/#the-website-says-this-form-is-not-available-right-now) in the installation guide.
