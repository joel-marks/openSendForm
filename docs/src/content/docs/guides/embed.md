---
title: Embed a form
description: Put an openSendForm form on your website, change its fields and look, and know what your visitors see when the connection fails.
---

The embed code puts a form on your website. It has two parts: a plain HTML form, and a script that connects the form to your openSendForm installation.

If an AI tool builds your website, read [Build with AI](/guides/build-with-ai/) as well.

## Before you start

You need:

- openSendForm on your hosting. See [Install on cPanel shared hosting](/guides/install/)
- a form in the admin panel, with your website's address under **Website addresses**. Before version 0.10.0 this field was called **Allowed origins**
- a way to edit the HTML of your website

## Copy the code

1. In the admin panel, open **Forms** and press **Edit** beside the form.
2. Go to **Add this form to your website**. The **Copy** button is in the top right corner of the code. It appears when you point at the code, and it always copies all of it.
3. Paste the code into the page, where the form should be.
4. Publish the page.

You can also press **Show all code**, select all of the code and copy it by hand.

Always copy the code from your own admin panel. It contains the address of your installation and the key of your form. The key is public, so it may be in your website's code.

### The two parts of the code

- **The form,** from `<form` to `</form>`: plain HTML with your fields, the notice about personal details and the button.
- **The script,** from `<script>` to `</script>`: it connects the form to your installation. If that fails, it keeps the visitor's message and says what happened.

Both parts are needed. Keep them together, and leave the script as it is.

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
- the notice about personal details, above the button. You may change its look and translate it, but do not remove it. See [The notice](#the-notice-about-personal-details)
- the consent tick box, if you turned it on. Do not tick it in advance
- the hidden field `_osf_hp`, a trap for spam robots. If it becomes visible and somebody fills it in, the message is thrown away
- the line "This form needs JavaScript.", which disappears by itself
- `type="submit"` and `disabled` on the button. The script turns the button on
- everything in the `<script>`

## The notice about personal details

Every form says what happens to the visitor's details:

> Example Ltd will use your details to respond to your message. Our form system normally deletes its copy once the message has been delivered. Privacy policy

Fill it in on the form's page, under **Forms**:

1. **Website owner (optional):** the name that visitors know. Without it, the notice starts with "We".
2. **Privacy policy (recommended):** the page on your website, such as `/privacy` or `/legal/privacy`. The code then has only that path, so the same code works on every website address of the form. If the policy is on another website, enter its full address, starting with `https://`. Without it there is no link.
3. Press **Save** in the bar at the top. If the form is on your website already, [the bar says what to do next](#when-you-need-new-code).

The notice is plain HTML with the attribute `data-osf-notice`, and its text is in a `<small>` element. So it is a little smaller than your other text, and your own CSS applies to it. For example:

```css
[data-osf-notice] small {
  font-size: 0.875rem;
}
```

You can translate it on your website. Say the same thing, no more and no less.

### A tick box for consent

Most contact forms do not need this. Use it only if you rely on consent, for example for sensitive details. Turn on **Ask for consent with a tick box**, save, and copy the code again. The form then has a required box that is not ticked, and the email says "Consent: yes".

If your CSS makes text fields as wide as the form, it may stretch the tick box too. This puts it back beside its text:

```css
[name="consent"] {
  display: inline;
  width: auto;
}
```

openSendForm accepts a message without the tick, because a website with older embed code would otherwise stop working. More in [the data protection guide](/guides/data-protection/#the-consent-tick-box).

## Visitors without JavaScript

By default they cannot send the form. It says "This form needs JavaScript." and its button does nothing.

To accept their messages, turn on **Allow submissions without JavaScript** on the form's page, save, and copy the code again. Then:

- a visitor without JavaScript is taken to the address of your openSendForm installation, which shows whether the message was sent
- there is less spam protection for those messages
- nothing changes for visitors with JavaScript

The setting is not available while the form uses Turnstile, because Turnstile needs JavaScript. openSendForm remembers your choice for when you turn Turnstile off.

## Attributes

These are on the `<form>` tag. The first five are filled in for you.

| Attribute | What it does |
| --- | --- |
| `data-osf-key` | Says which form it is |
| `data-osf-url` | The address of your openSendForm installation |
| `data-osf-embed` | The format of the embed code |
| `data-osf-turnstile` | The form uses Turnstile, so the script keeps a place free for it |
| `data-osf-load="focus"` | Loads nothing until somebody uses the form. You may change it to `near`, see [below](#when-the-form-connects) |

You can add these yourself:

| Attribute | What it does |
| --- | --- |
| `data-osf-theme` | `light` or `dark` for the Turnstile box. Without it, or with `system`, the box follows the visitor's device |
| `data-osf-layout="none"` | Leaves the button where your page puts it |
| `data-osf-ui="none"` | Shows no messages. You must then show every message yourself, with your own script |

### When the form connects

Nothing is contacted until the form is used. The form connects when somebody clicks in it, moves into a field or presses the button. Opening the privacy policy from the form does not count. You do not have to delay the script yourself.

If you want the Turnstile box to be ready earlier, change `data-osf-load="focus"` to `data-osf-load="near"`. The form then connects when the visitor scrolls to within about one screen of it, before they do anything. Code from before version 0.10.0 always works like that.

## Styling

The form is part of your page, so your own CSS applies to the fields and the button. You can add classes to all of them.

For the parts that openSendForm adds, set these variables in your CSS:

| Variable | What it changes |
| --- | --- |
| `--osf-accent` | The **Send another** button. Without it, the button looks like the text around it |
| `--osf-on-accent` | The text on that button |
| `--osf-error` | Error messages, and the outline of a field with an error |
| `--osf-radius` | Rounded corners of messages and their buttons |
| `--osf-border` | The border of messages |

Variables from older versions that are not in this table do nothing now. You can leave them or remove them.

```css
form {
  --osf-accent: darkgreen;
  --osf-radius: 0;
}
```

### After a message is sent

One message takes the place of the form: "Message sent", with the button **Send another**. It uses the font and colours of your form. It is at least as high as the form was, so the rest of your page does not move.

### The button and the Turnstile box

The send button is at the right edge of the form, below the notice. If the form uses Turnstile, the box is at the left edge of the same row. In a narrow form the button is below the box. Until the form is used, the box has a dashed outline and the text "Security check starts when you use the form". It goes when the check appears. In code from before version 0.13.0, the box is an empty grey area.

The button moves into that row when the page loads, so a CSS rule such as `form > button` does not apply. Give the button a class instead. To place the button yourself, add `data-osf-layout="none"`.

Code from before version 0.12.0 keeps its own layout, with the button on the left. Copy the new code once to change that. Only a form with Turnstile and code from before version 0.10.0 changes by itself: that code keeps no place free for the box, so the row is made when the form connects.

The Turnstile box always has square corners. If your CSS has a rule for `.osf-cf`, for example with `border-radius`, remove it.

The widget has a fixed size: 300 by 65 pixels, or 150 by 140 in a very narrow form. Do not scale it.

## Events

You do not need these for a normal form. Your own script can listen for them on the `<form>` element, for example to count sent messages:

| Event | When |
| --- | --- |
| `osf:ready` | The form is connected, also after a failure |
| `osf:submit` | Sending starts |
| `osf:success` | openSendForm has confirmed the message |
| `osf:error` | Something went wrong. `detail.code` and `detail.message` say what |

```js
document.addEventListener('osf:success', () => {
  console.log('Message sent');
});
```

## WordPress and page builders

### WordPress

1. Sign in to WordPress as an administrator. WordPress removes forms from the text of some other users.
2. Open the page and add a **Custom HTML** block.
3. Paste the whole embed code into it, in one piece. If the block has tabs, use **HTML**, also for the script.
4. Publish the page.

In the classic editor, paste the whole code on the **Code** tab. Older versions call it **Text**. Do not paste it on the **Visual** tab.

:::caution[Code from before version 0.7.0]
WordPress breaks the script of older embed code, and the form keeps saying "This form needs JavaScript." Upgrade openSendForm, copy the code again and replace all of it. If you changed the fields, keep them and replace only the script.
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

When everything works, the button shows that it is sending. Then a message in the place of the form says **Message sent**. It only appears when openSendForm has confirmed the message.

If the connection fails, the visitor stays on your website and keeps the text. A small dialog appears over the form, and nothing on the page moves:

| Message | What it means |
| --- | --- |
| "This form is not available right now" | The form could not connect, and nothing was typed yet |
| "This form cannot send right now" | The connection failed while the visitor was typing |
| "Your message has not been sent" | The visitor pressed the button, but the message did not leave |
| "We could not confirm that your message was sent" | The message left, but no answer came back. It may have arrived |

The dialog has two buttons. **Try again** connects again, and sends the message if the visitor had pressed the button before. **Back to form** closes the dialog, with everything typed still there.

The dialog never appears while somebody is typing. The form also tries again by itself. When it gets through, the dialog goes away. If a message was not sent or not confirmed, a line beside the button says so. The form never sends a message again unless the visitor asks for it.

Code from before version 0.13.0 shows its message beside the button or in place of the fields, with a **Copy message** button. Copy the new code once to change that.

## When you need new code

An upgrade of openSendForm does not force you to change your website. Only these settings do:

- **Website owner**
- **Privacy policy**
- **Ask for consent with a tick box**, and its text
- **Allow submissions without JavaScript**, see [above](#visitors-without-javascript)
- turning **Cloudflare Turnstile** on or off

When you replace the code, keep your own fields, classes, translations and the attributes that you added yourself.

The bar at the top of the form's page tells you where you stand:

| The bar says | What to do |
| --- | --- |
| "Unsaved changes." | Press **Save** or **Discard**. The bar also says so if your website will need new code after saving |
| "Your website needs the new code." | Update your website, then press **Mark as done** |
| "Newer code is available. Your current code keeps working." | Nothing, unless you want the improvements, such as the [dialog](#what-visitors-see) of version 0.13.0, or your website runs on WordPress. See [WordPress](#wordpress) |

To update your website:

1. Press **Copy code** and replace all of the code on your website. If you changed the fields, press **What changed** instead. It shows the old and new lines, with a **Copy** button for each part. Your own fields can stay.
2. Publish the page.
3. Press **Mark as done**.

openSendForm cannot see your website. It remembers the code that you copied first, and after that the code that you marked as done. That is why the bar stays until you press **Mark as done**, also after you copied the code. Without JavaScript in your browser it cannot notice the first copy.

## Test it

1. Open the published page. Use its web address, not a file on your computer.
2. Check that "This form needs JavaScript." is gone, and that the notice above the button is right.
3. Look at it on a phone too.
4. Send one message with a real email address.
5. Check the inbox, and **Submissions** in the admin panel.

To see what visitors get when the connection fails:

1. Open the page and fill in the form, but do not send it.
2. Turn off your internet connection.
3. Press the button. A dialog appears over the form. Press **Back to form**: your text must still be there.
4. Turn the connection on again. After a moment, a line beside the button says that the form is connected again.

To test on your own computer first, see [Test forms locally](/guides/local-testing/).

If it does not work, see [the problems and fixes](/guides/install/#the-website-says-this-form-is-not-available-right-now) in the installation guide.
