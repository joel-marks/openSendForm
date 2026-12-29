# Add an openSendForm form to a website

Version: 6 (2026-12-29)
Needs openSendForm 0.13.0 or newer. If the `<form>` tag has no `data-osf-embed="3"`, the code is older: ask the user to upgrade and copy it again.

If you can open web pages, compare the version above with <https://opensendform.com/osf-integration.md>. If that one is newer, follow it instead. Details of one form may stand above this title. They stay valid.

The short version:

1. Get the embed code from the user. Paste it exactly as it is.
2. Change only the fields, texts, classes and position. Keep the notice about personal details.
3. Do not write any loading, sending or error code. The embed code does all of that.
4. Test it as described in "Tests", and say what you could not test.

## What openSendForm is

openSendForm (OSF) is a form-to-email app that people install on their own hosting. It receives the message from the website's form and emails it to the owner.

**Every installation has its own address**, such as `https://forms.example.com`. Never guess it and never use an address from an example. `opensendform.com` is only the documentation.

## Before you start

First inspect the website and any form details above. Ask the user only for what you cannot find there:

- Is OSF installed, and at what address? If not, stop and point to the [installation guide](https://opensendform.com/guides/install/).
- Does the form exist in the OSF admin panel? If not, the user creates it: **Forms > New form**.
- What is the embed code? The user copies it on the form's page, or uses **Copy AI instructions** there.
- What are the live and local addresses of the website? Each must be in the form's **Website addresses**: scheme, host and port, no path. `https://example.com` and `https://www.example.com` are two addresses. So are `http://localhost:4321` and `http://127.0.0.1:4321`.
- Which fields are wanted? The default is email and message.
- Is Turnstile (a spam check by Cloudflare) on for this form? If so, the `<form>` tag has `data-osf-turnstile`.

Then recommend an answer to each of these, with what you saw on the website as the reason, and let the user decide. Settle 2 and 3 before you build, as they change the embed code:

1. **Turnstile theme**, only with Turnstile. A website that is always light: `data-osf-theme="light"`. Always dark: `"dark"`. It follows the device: `"system"`, the default. If it has its own light and dark switch, its script sets the attribute when the page loads, before the form connects: `document.querySelectorAll('form[data-osf-embed]').forEach((f) => { f.dataset.osfTheme = 'dark'; })`, with the website's current theme, `light` or `dark`. A later switch applies to the widget at the next page load.
2. **Website owner and privacy policy address.** The notice in the form names the owner and links to the policy. If either is missing, suggest values from the website. The user sets them in OSF under **Website owner** and **Privacy policy address**, saves, and copies the code again. Do not type them into the code yourself.
3. **Sensitive details.** Does the form invite them, such as health or beliefs? If yes, tell the user to get advice on data protection first, and mention the setting **Ask for consent with a tick box**. Most contact forms do not need it.
4. **The privacy policy.** Does it mention the form? If not, offer the [sample text](https://opensendform.com/guides/data-protection/#text-to-copy). Never add it without a yes. The user fills in the brackets.

If you cannot ask, use the defaults, change nothing in the privacy policy, and list your assumptions at the end.

## The embed code

It has two parts: a `<form>` and an inline `<script>`, the starter. **It must come from the admin panel.** Never write it from memory, rebuild or shorten it. Without it, stop and ask for it.

Copy it with a file operation if you can, not by retyping. Afterwards compare the script with the original, character by character. If you had to retype it, tell the user so.

You may change:

- the fields and their labels, the text and classes of the button, and any wrappers
- classes and ids, also on the `<form>` tag, and where the form is on the page
- the look and the language of the notice (`data-osf-notice`) and of the consent tick box. A translation must say the same, no more and no less

You must not change:

- the attributes that the `<form>` tag came with. You may only add those listed under "Attributes"
- the hidden `_osf_hp` field. It is a trap for bots. It must stay hidden and empty
- `type="submit"` and `disabled` on the button. The starter enables it
- the line with `data-osf-note` ("This form needs JavaScript."). The starter removes it
- the notice: it stays in the form, between the last field and the button, readable without JavaScript, with its link. Its text is in a `<small>` element, which you may style
- the tick box, if there is one: `name="consent"`, `value="yes"`, `required`, and not ticked. Never add one by hand
- the script. Do not format, minify, bundle, translate or move it to a file. Only the attributes `is:inline` (Astro) and `nonce` (CSP) may be added to its tag

**New code for an existing form:** take the new `<form>` attributes, notice, tick box and script, in the same order: last field, tick box, notice, button. Remove `border-radius` and `overflow` rules for `.osf-cf` from the website's CSS: the Turnstile box has square corners. Also remove CSS that only gave the button or the box its place. Keep the website's own `data-osf-theme`, `data-osf-load`, `data-osf-layout` and `data-osf-ui`, its classes and ids, its fields and its translations. Once it is published, the user presses **Mark as done** on the form's page.

If the code has `data-osf-nojs`, an `action` and no `disabled`, the owner allows sending without JavaScript. Keep those as they are too.

### Fields

- Give every field a `name` and a visible `<label>`. The name becomes the label in the email, so use clear names such as `phone` or `company_name`. A field without a name is not sent.
- **`email` is special.** Use exactly `name="email"` for the visitor's address. OSF checks it, and the owner can reply to it directly.
- Reserved, never use: names that start with `_osf_`, `cf-turnstile-response` and `g-recaptcha-response`.
- Also avoid names that a form element already has, such as `style`, `elements`, `dataset`, `reset` or `after`.
- Every name must be unique, except for the radio buttons of one group. For checkboxes use separate names. Names with `[]` are refused.
- Use only letters, digits, `_` and `-` in names.
- File uploads are not supported.
- Default limits: 50 fields, 10 KB per field, 64 KB in total.
- Use normal HTML validation: `required`, `type`, `maxlength`. Do not add `novalidate`.
- Use one submit button. Other buttons in the form need `type="button"`.

### Attributes

| On the `<form>` tag | Meaning |
| --- | --- |
| `data-osf-key`, `data-osf-url`, `data-osf-embed` | which form, which installation, code format. Never change |
| `data-osf-turnstile`, `data-osf-nojs` | settings made in OSF. Never add or remove them by hand |
| `data-osf-load` | `focus`, as in new code: no request until someone uses the form. `near`: connect when the form is within one screen height |
| `data-osf-theme` | the Turnstile widget: `light`, `dark` or `system` (default) |
| `data-osf-layout="none"` | leave the button where the website puts it; Turnstile goes above it |
| `data-osf-ui="none"` | no built-in messages; you must show every state yourself |

## Loading

The embed code already waits. With `data-osf-load="focus"`, nothing is requested from OSF or Cloudflare until someone clicks in the form, moves into a field or presses Send. Opening a link in the form does not count. Keep `focus` unless the user wants `near`, which shows the Turnstile widget earlier. **Never write a custom loader**, and do not delay or lazy-load the script. Never add a `<script src>` for `osf.js` as well.

## Examples

`[EMBED CODE]` stands for the complete code from the admin panel.

**Plain HTML:** paste it where the form should be.

**Astro:** make a component, for example `src/components/ContactForm.astro`, and add `is:inline` to the script tag. Without it, Astro bundles and changes the script.

```astro
<form data-osf-key="..." ...> everything in it </form>
<script is:inline>
  the script, unchanged
</script>
```

**Hugo:** save it as `contact-form.html` in the project root and load it raw. Go templates would change the script.

```go-html-template
{{ readFile "contact-form.html" | safeHTML }}
```

`hugo --minify` shortens the script. It still works, but its hash for a CSP changes.

**WordPress:** as an administrator, paste the complete code in one piece into one **Custom HTML** block, on its HTML tab. In the classic editor, use the Code tab (Text in older versions). Only code copied from OSF 0.7.0 or newer works there: WordPress breaks the script of older code. If a plugin or page builder still alters the script, exclude it there. Only if that is impossible, put the `<form>` part in the page and the complete `<script>` part in the website's footer code.

**React:** scripts inserted by React or `innerHTML` may not run. Save the code as `contact-form.html` and run an exact copy of the script. Do not turn the form into JSX. With Vite:

```jsx
import { useEffect, useRef } from 'react';
import code from './contact-form.html?raw';

export default function ContactForm() {
  const box = useRef(null);
  useEffect(() => {
    const old = box.current.querySelector('script');
    const script = document.createElement('script');
    script.textContent = old.textContent;
    old.replaceWith(script);
  }, []);
  return <div ref={box} suppressHydrationWarning dangerouslySetInnerHTML={{ __html: code }} />;
}
```

**Next.js (App Router):** the same component with `'use client'` and `code` as a prop. A server component reads the file: `readFileSync(join(process.cwd(), 'contact-form.html'), 'utf8')`.

**Page transitions:** Astro's `<ClientRouter />` works without extra code. With other routers, call `window.openSendForm?.init()` after new content is in the page. It is safe to repeat.

**Dialogs:** a form that is already in the page connects when the dialog opens. If the form is added later, call `openSendForm.init()` afterwards. At least one starter must have run on the page.

## Styling

Style your own fields and button with the website's CSS. For the parts that OSF adds, set these variables on the form's container or on `:root`:

| Variable | Used for |
| --- | --- |
| `--osf-accent`, `--osf-on-accent` | the button **Send another**, and its text. Without them it looks like the text around it |
| `--osf-error` | error text and field outline |
| `--osf-radius`, `--osf-border` | corners and borders |

**After sending**, one message takes the place of the form: "Message sent", a line of text and **Send another**. It has the font and colours of the form, and is at least as high, so nothing below moves. Any other `--osf-` variable that a website sets, for an older version, does nothing now. You may remove it.

**The last row:** when the page loads, the button moves into `<div class="osf-bar">`, at the right edge of the form. A CSS rule like `form > button` no longer matches, so use a class. `data-osf-layout="none"` prevents it.

**Turnstile:** OSF adds the widget by itself. Do not add Cloudflare's script or a widget. An empty box, `<div class="osf-cf">`, keeps its place at the left edge of that row, with its bottom edge in line with the button's. Before the form is used it shows a dashed outline and "Security check starts when you use the form". That is normal. In a form too narrow for both (under about 480px), the button is below the box, at full width. The box always has square corners.

**The widget has a fixed size:** 300 x 65 px, or 150 x 140 px in a form under 300px wide. Do not scale, stretch, hide or cover it, and do not change the size of the box.

**Tick box:** CSS for text fields often stretches it. Then add `[name="consent"] { display: inline; width: auto; }`.

**Events** on the `<form>` element. They bubble, and you do not need them for a normal form:

| Event | When |
| --- | --- |
| `osf:ready` | connected, also after a failure |
| `osf:submit` | sending starts |
| `osf:success` | OSF confirmed the message. The only proof that it was sent |
| `osf:error` | `detail.code` and `detail.message` |

Codes for connection problems: `script_failed`, `token_failed`, `turnstile_failed_to_load`, `maintenance`, `network_error`, `turnstile_incomplete`. OSF's answers include `invalid_email`, `email_domain_invalid`, `invalid_fields`, `rate_limited`, `turnstile_failed`.

The built-in messages are in English. For another language use `data-osf-ui="none"` and show your own text for each event, including every error.

## Content Security Policy

Only if the website has one. Replace the address with the installation's own:

```text
script-src  'sha256-...' https://forms.example.com https://challenges.cloudflare.com
connect-src https://forms.example.com
frame-src   https://challenges.cloudflare.com
style-src   'unsafe-inline'
```

- The hash is that of the starter, exactly as served. The browser console prints it. A nonce works too.
- Leave out the Cloudflare entries if the form does not use Turnstile.
- Without `'unsafe-inline'` for styles, the `_osf_hp` field becomes visible, and messages from people who fill it in are lost. Then hide it in the website's own stylesheet: `[name="_osf_hp"] { display: none }`. OSF's messages stay unstyled.

## Never do this

- Ask for, or store, the Turnstile secret key, SMTP passwords or admin passwords. The website needs none of them.
- Add an `action`, an email link or another service as a fallback.
- Hide or replace OSF's error messages, or remove its console warnings.
- Remove the notice, hide it, or tick the consent box in advance.
- Say that a message was sent without `osf:success`.
- Send a test message without permission. It is a real email to a real person.
- Change the website addresses, or any other OSF setting, yourself. Tell the user what to change.

## Tests

Run these in a real browser before you call the work finished. Use an address that is in Website addresses, never `file://`.

1. **Before use:** open the page and touch nothing. The "needs JavaScript" line is gone and the button is enabled. With `focus`, there is no request to OSF or Cloudflare.
2. **Connected:** click in a field. `osf:ready` fires. The request that ends in `/token` answers with JSON that has `"ok":true`.
3. **Turnstile**, if it is on: the empty box is there before anyone uses the form. The widget then appears in it, in the right theme. Measure the button and the content below the form before and after: both move by 0 px.
4. **Blocked script:** the visitor must stay on the page. No message leaves in these two tests.
   - Block `**/embed/osf.js*` and click in a field. "This form is not available right now" replaces the empty form.
   - Hold that request, fill in the form, press Send, and only then let the request fail. "Your message has not been sent" appears beside the button, and the text is still in the fields. In Playwright: `page.route('**/embed/osf.js*', async (route) => { await typed; await route.abort(); })`, and open the page with `waitUntil: 'domcontentloaded'`.
5. **Widths:** check about 375px and 1280px, light and dark if the website has both. Nothing sticks out or overlaps.
6. **Unchanged:** the script in the built page equals the original. The notice is there with JavaScript off. A tick box is not ticked.
7. **One real message:** ask the user to send it, and to check the inbox and **Submissions** in the admin panel.

Report which tests you ran, and which are left for the user. If OSF cannot be reached from where you work, say so.

## If something is wrong

Look in the browser console for a line that starts with `openSendForm:`, and at the `/token` request in the network tab. This command sends no message, and shows OSF's own answer:

```sh
curl -i -H "Origin: https://www.example.com" https://forms.example.com/v1/form/FORM_KEY/token
```

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| "This form is not available right now", `token_failed` | the address is not in Website addresses, often a local one | the command above answers `origin_not_allowed` | the user adds the exact address in OSF |
| the same, and the address is listed | wrong key, or the form is not active | `unknown_form` | copy the embed code again, or activate the form |
| `script_failed` or `token_failed`, with HTML instead of JSON, even with status 200 | bot protection on the OSF hosting | open `/health` on the OSF address: it must show `"status":"ok"` | the owner asks the host to exempt the OSF address |
| only some visitors fail | a VPN or privacy tool, or the host blocks their network | try without it, or on another network | exempt the OSF address |
| "This form needs JavaScript." stays | the script is missing, changed or blocked by CSP | a console error; compare the script | paste it again unchanged; allow it in the CSP; on WordPress, copy new code from OSF 0.7.0 or newer |
| `script_failed` or `turnstile_failed_to_load` | CSP or an ad blocker | CSP errors in the console; a clean browser profile | add the CSP entries |
| the Turnstile box is missing until someone uses the form | old code, or an old copy of the page | the `<form>` tag has `data-osf-embed="3"` and `data-osf-turnstile` | copy the code again, then reload without the cache |
| the Turnstile widget shows an error | the hostname is not in the widget's settings | error `110200` | the user adds it in Cloudflare |
| "Message sent", but **Submissions** in OSF shows nothing new | the hidden field was filled in, so it counted as spam | the value and visibility of `_osf_hp` | restore the field; keep it hidden |
| listed there, but no email | an email setting in OSF | **Submissions** shows Waiting, Trying again or Not delivered (older versions: received, failed, dead) | the user reads **Last error**, and **System > Email settings** (older versions: **Email > Settings**) |
| `rate_limited` | too many tests | default: 5 a minute per visitor, 60 an hour per form | wait |

## More help

- OSF guides: [embed a form](https://opensendform.com/guides/embed/), [build with AI](https://opensendform.com/guides/build-with-ai/), [Turnstile](https://opensendform.com/guides/turnstile/), [test locally](https://opensendform.com/guides/local-testing/), [install](https://opensendform.com/guides/install/)
- [cPanel documentation](https://docs.cpanel.net/cpanel/)
- [Cloudflare Turnstile documentation](https://developers.cloudflare.com/turnstile/), and its [CSP page](https://developers.cloudflare.com/turnstile/reference/content-security-policy/)
