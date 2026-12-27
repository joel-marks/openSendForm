# Add an openSendForm form to a website

Version: 2 (2026-12-27)

These are instructions for an AI coding tool. People can read them too. If you can open web pages, compare the version above with <https://opensendform.com/osf-integration.md>. If that one is newer, follow it instead. Details of one form may stand above this title. They stay valid.

The short version:

1. Get the embed code from the user. Paste it exactly as it is.
2. Change only the fields, labels, button text, classes and position.
3. Do not write any loading, sending or error code. The embed code does all of that.
4. Test it as described in "Tests", and say what you could not test.

## What openSendForm is

openSendForm (OSF) is a free form-to-email app that people install on their own hosting. The website shows the form. The OSF installation receives the message and emails it to the owner.

There is no central service. **Every installation has its own address**, such as `https://forms.example.com`. Never guess it and never use an address from an example. `opensendform.com` is only the documentation.

## Before you start

First look in the project and in any form details above. Ask the user only for what you cannot find there:

- Is OSF installed, and at what address? If not, stop and point to the [installation guide](https://opensendform.com/guides/install/).
- Does the form exist in the OSF admin panel? If not, the user creates it: **Forms > New form**.
- What is the embed code? The user gets it with **Copy embed code** or **Copy AI instructions** on the form's page.
- What are the live and local addresses of the website? Each must be in the form's **Allowed origins**: scheme, host and port, no path. `https://example.com` and `https://www.example.com` are two origins. So are `http://localhost:4321` and `http://127.0.0.1:4321`.
- Which fields are wanted? The default is email and message.
- Is Turnstile (a spam check by Cloudflare) on for this form?
- Does the website's privacy page limit loading from other hosts before the visitor acts? If so, use `data-osf-load="focus"`.
- Is a public contact email wanted, for when the form cannot connect? The user sets it as **Contact email** in OSF. It is visible in the page's code. Changing it changes the embed code.

If you cannot ask, use the defaults and list your assumptions at the end.

## The embed code

It has two parts: a `<form>` and an inline `<script>`, the starter. **It must come from the admin panel.** Never write it from memory, rebuild it, shorten it, or take it from another website. Without it, stop and ask for it.

Copy it with a file operation if you can, not by retyping. Afterwards compare the script with the original, character by character. If you had to retype it, tell the user so.

You may change:

- the fields and their labels, the text and classes of the button, and any wrappers
- classes and ids, also on the `<form>` tag, and where the form is on the page

You must not change:

- the attributes that the `<form>` tag came with. You may only add those listed under "Attributes"
- the hidden `_osf_hp` field. It is a trap for bots. It must stay hidden and empty
- `type="submit"` and `disabled` on the button. The starter enables it
- the line with `data-osf-note` ("This form needs JavaScript."). The starter removes it
- the script. Do not format, minify, bundle, translate or move it to a file. Only the attributes `is:inline` (Astro) and `nonce` (CSP) may be added to its tag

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
| `data-osf-contact` | the public contact email. Set it in OSF, not by hand |
| `data-osf-load="focus"` | no request at all until someone uses the form |
| `data-osf-layout="none"` | leave the button where it is; Turnstile goes above it |
| `data-osf-ui="none"` | no built-in messages; you must show every state yourself |

## Loading

The embed code already waits: it makes no request until the form is within about one screen height, or someone uses it. **Never write a custom loader**, and do not delay or lazy-load the script. Never add a `<script src>` for `osf.js` as well.

If nothing may load before the visitor acts, add `data-osf-load="focus"` to the `<form>` tag. It then connects when someone clicks or focuses the form.

## Examples

`[EMBED CODE]` stands for the complete code from the admin panel.

**Plain HTML:** paste it where the form should be.

**Astro:** make a component, for example `src/components/ContactForm.astro`, and add `is:inline` to the script tag. Without it, Astro bundles and changes the script.

```astro
<form data-osf-key="..." ...> fields </form>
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
| `--osf-accent`, `--osf-on-accent` | the buttons in the confirmation, and their text |
| `--osf-error` | error text and field outline |
| `--osf-radius`, `--osf-border` | corners and borders |
| `--osf-surface`, `--osf-overlay-bg` | the confirmation box, and the layer behind it |

On a dark website, set `--osf-surface` and `--osf-overlay-bg`, because they are light by default.

**Turnstile:** OSF adds the widget by itself. Do not add Cloudflare's script or a widget. The button moves into `<div class="osf-row">` beside the widget, or below it in a narrow form. A CSS rule like `form > button` then no longer matches, so use a class. `data-osf-layout="none"` keeps the button in place.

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

- The hash is that of the starter, exactly as served. The browser console prints it when it blocks the script. A nonce works too.
- Leave out the Cloudflare entries if the form does not use Turnstile.
- Without `'unsafe-inline'` for styles, the `_osf_hp` field becomes visible, and messages from people who fill it in are lost. Then hide it in the website's own stylesheet: `[name="_osf_hp"] { display: none }`. OSF's messages stay unstyled.

## Never do this

- Ask for, or store, the Turnstile secret key, SMTP passwords or admin passwords. The website needs none of them.
- Add an `action`, a `mailto:` or another service as a fallback.
- Hide or replace OSF's error messages, or remove its console warnings.
- Say that a message was sent without `osf:success`.
- Send a test message without permission. It is a real email to a real person.
- Change the allowed origins, or any other OSF setting, yourself. Tell the user what to change.

## Tests

Run these in a real browser before you call the work finished. Use an address that is in Allowed origins, never `file://`.

1. **Connected:** scroll to the form. The "needs JavaScript" line is gone, the button is enabled, and `osf:ready` fires. The request that ends in `/token` answers with JSON that has `"ok":true`.
2. **Turnstile**, if it is on: the widget is visible beside or above the button.
3. **Blocked script:** the visitor must stay on the page. No message leaves in these two tests.
   - Block `**/embed/osf.js*` and open the page. "This form is not available right now" replaces the empty form.
   - Hold that request, fill in the form, press Send, and only then let the request fail. "Your message has not been sent" appears beside the button, and the text is still in the fields. In Playwright: `page.route('**/embed/osf.js*', async (route) => { await typed; await route.abort(); })`, and open the page with `waitUntil: 'domcontentloaded'`.
4. **Widths:** check about 375px and 1280px. Nothing sticks out or overlaps.
5. **Unchanged:** the script in the built page equals the original.
6. **One real message:** ask the user to send it, and to check the inbox and **Submissions** in the admin panel.

Report which tests you ran, and which are left for the user. If OSF cannot be reached from where you work, say so.

## If something is wrong

Look in the browser console for a line that starts with `openSendForm:`, and at the `/token` request in the network tab. This command sends no message, and shows OSF's own answer:

```sh
curl -i -H "Origin: https://www.example.com" https://forms.example.com/v1/form/FORM_KEY/token
```

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| "This form is not available right now", `token_failed` | the address is not in Allowed origins, often a local one | the command above answers `origin_not_allowed` | the user adds the exact origin in OSF |
| the same, and the origin is listed | wrong key, or the form is not active | `unknown_form` | copy the embed code again, or activate the form |
| `script_failed` or `token_failed`, with HTML instead of JSON, even with status 200 | bot protection on the OSF hosting | open `/health` on the OSF address: it must show `"status":"ok"` | the owner asks the host to exempt the OSF address |
| only some visitors fail | a VPN or privacy tool, or the host blocks their network | try without it, or on another network | exempt the OSF address; set a contact email |
| "This form needs JavaScript." stays | the script is missing, changed or blocked by CSP | a console error; compare the script | paste it again unchanged; allow it in the CSP; on WordPress, copy new code from OSF 0.7.0 or newer |
| `script_failed` or `turnstile_failed_to_load` | CSP or an ad blocker | CSP errors in the console; a clean browser profile | add the CSP entries |
| the Turnstile widget shows an error | the hostname is not in the widget's settings | error `110200` | the user adds it in Cloudflare |
| "Message sent", but **Submissions** in OSF shows nothing new | the hidden field was filled in, so it counted as spam | the value and visibility of `_osf_hp` | restore the field; keep it hidden |
| listed there, but no email | an email setting in OSF | **Submissions** shows Waiting, Trying again or Not delivered (older versions: received, failed, dead) | the user reads **Last error**, and **Email > Settings** |
| `rate_limited` | too many tests | default: 5 a minute per visitor, 60 an hour per form | wait |

## More help

- OSF guides: [embed a form](https://opensendform.com/guides/embed/), [build with AI](https://opensendform.com/guides/build-with-ai/), [Turnstile](https://opensendform.com/guides/turnstile/), [test locally](https://opensendform.com/guides/local-testing/), [install](https://opensendform.com/guides/install/)
- [cPanel documentation](https://docs.cpanel.net/cpanel/)
- [Cloudflare Turnstile documentation](https://developers.cloudflare.com/turnstile/), and its [CSP page](https://developers.cloudflare.com/turnstile/reference/content-security-policy/)
