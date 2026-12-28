<?php

declare(strict_types=1);

namespace OpenSendForm\Admin;

use InvalidArgumentException;
use OpenSendForm\Auth\AuthService;
use OpenSendForm\Auth\Csrf;
use OpenSendForm\Http\ClientIpResolver;
use OpenSendForm\Embed\AiInstructions;
use OpenSendForm\Embed\EmbedCode;
use OpenSendForm\Embed\EmbedStatus;
use OpenSendForm\Form\FormRepository;
use OpenSendForm\Form\PrivacySettings;
use OpenSendForm\Submission\SubmissionRepository;
use OpenSendForm\Turnstile\TurnstileFaults;
use OpenSendForm\Turnstile\TurnstileKeys;
use PDOException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Admin form-management screens: list, create, edit and enable/disable.
 *
 * All validation and normalisation is delegated to FormRepository — the
 * controller only marshals request input, decides what the Turnstile fields mean, and
 * re-renders inline on failure with the submitted values preserved. The
 * Turnstile secret is write-only: a stored one is never shown; the edit screen
 * shows a set/not-set indicator instead.
 *
 * A new recipient for an existing form needs the current password: whoever gets the
 * messages is what a stolen session would change.
 */
final class FormsController
{
    // --- List -------------------------------------------------------------

    public static function index(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $forms = self::forms($c)->listForms();
        $installUrl = self::installUrl($request);

        return AdminView::renderPage($c, $response, 'forms_list', [
            'title' => 'Forms',
            'forms' => $forms,
            'turnstileFaults' => array_filter(array_map(
                static fn (array $form): ?string => self::turnstileFault($c, $form),
                array_column($forms, null, 'id')
            )),
            'embedChanged' => array_map(
                static fn (array $form): bool => EmbedStatus::of($form, $installUrl)->notice === EmbedStatus::CHANGED,
                array_column($forms, null, 'id')
            ),
        ], 'forms');
    }

    // --- Create -----------------------------------------------------------

    public static function createForm(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        return AdminView::renderPage($c, $response, 'form_edit', self::blankFormVars($c), 'forms');
    }

    public static function create(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        $data = self::formData($request);

        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            return self::renderInvalid($c, $request, $response, null, $data, 'Your session expired. Please try again.', 400);
        }

        $input = self::readInput($data);

        try {
            $origins = self::forms($c)->normaliseOrigins($input['origins']);
            $privacy = self::privacy($input, $origins, '');
            $turnstile = self::resolveTurnstile($input, null);
            $checked = !$turnstile['on'] || self::turnstileKeys($c)->check((string) $turnstile['secret']);
            $form = self::forms($c)->createForm(
                $input['name'],
                $input['recipient'],
                $origins,
                $input['keepDays'],
                true,
                $input['allowNojs'],
                $input['confetti']
            );
            self::forms($c)->setPrivacy((int) $form['id'], $privacy);
            self::turnstileKeys($c)->save((int) $form['id'], $turnstile['on'], $turnstile['sitekey'], $turnstile['secret']);
        } catch (InvalidArgumentException $e) {
            return self::renderInvalid($c, $request, $response, null, $data, $e->getMessage(), 422);
        }

        self::flash($c)->success('Form "' . $form['name'] . '" created.');
        if (!$checked) {
            self::flash($c)->info(TurnstileKeys::NOT_CHECKED);
        }

        // Land on the new form's own page, scrolled to its embed-code panel, so
        // the snippet to paste is immediately in front of the operator rather
        // than back on the bare list.
        return self::redirect($response, '/admin/forms/' . (int) $form['id'] . '/edit#embed');
    }

    // --- Edit -------------------------------------------------------------

    public static function editForm(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        $form = self::forms($c)->findById((int) ($args['id'] ?? 0));
        if ($form === null) {
            self::flash($c)->error('That form no longer exists.');

            return self::redirect($response, '/admin/forms');
        }

        $vars = self::formVars($c, $form) + self::embedVars($form, self::installUrl($request))
            + ['showChanges' => ($request->getQueryParams()['changes'] ?? '') === '1'];

        return AdminView::renderPage($c, $response, 'form_edit', $vars, 'forms');
    }

    public static function update(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        $form = self::forms($c)->findById((int) ($args['id'] ?? 0));
        if ($form === null) {
            self::flash($c)->error('That form no longer exists.');

            return self::redirect($response, '/admin/forms');
        }

        $data = self::formData($request);

        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            return self::renderInvalid($c, $request, $response, $form, $data, 'Your session expired. Please try again.', 400);
        }

        $input = self::readInput($data);

        if (self::recipientChanges($form, $data)) {
            $denied = self::confirmPassword($c, $request, $data);
            if ($denied !== null) {
                $status = $denied === AuthService::RATE_LIMITED_MESSAGE ? 429 : 401;

                return self::renderInvalid($c, $request, $response, $form, $data, $denied, $status, true);
            }
        }

        try {
            $origins = self::forms($c)->normaliseOrigins($input['origins']);
            $privacy = self::privacy($input, $origins, (string) $form['privacy_url']);
            $turnstile = self::resolveTurnstile($input, $form['turnstile_secret']);
            // A secret that is in use already needs no check; TurnstileKeys looks at its faults.
            $checked = !$turnstile['on']
                || ($turnstile['secret'] === $form['turnstile_secret'] && TurnstileKeys::on($form))
                || self::turnstileKeys($c)->check((string) $turnstile['secret']);
            self::forms($c)->updateForm(
                (int) $form['id'],
                $input['name'],
                $input['recipient'],
                $origins,
                $input['keepDays'],
                $input['allowNojs'],
                $input['confetti']
            );
            self::forms($c)->setPrivacy((int) $form['id'], $privacy);
            self::turnstileKeys($c)->save((int) $form['id'], $turnstile['on'], $turnstile['sitekey'], $turnstile['secret']);
        } catch (InvalidArgumentException $e) {
            return self::renderInvalid($c, $request, $response, $form, $data, $e->getMessage(), 422);
        }

        // The bar on the page says so, unless it has something more important to say.
        self::flash($c)->add('saved', 'Saved.');
        if (!$checked) {
            self::flash($c)->info(TurnstileKeys::NOT_CHECKED);
        }

        return self::redirect($response, '/admin/forms/' . (int) $form['id'] . '/edit');
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $data
     */
    private static function recipientChanges(array $form, array $data): bool
    {
        return trim((string) ($data['recipient'] ?? '')) !== $form['recipient_email'];
    }

    /** @param array<string, mixed> $data */
    private static function confirmPassword(ContainerInterface $c, ServerRequestInterface $request, array $data): ?string
    {
        /** @var AuthService $auth */
        $auth = $c->get(AuthService::class);
        /** @var ClientIpResolver $resolver */
        $resolver = $c->get(ClientIpResolver::class);
        $forwardedFor = $request->getHeaderLine('X-Forwarded-For');
        $ip = $resolver->resolve(
            (string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''),
            $forwardedFor === '' ? null : $forwardedFor
        );
        $admin = $auth->currentAdmin();

        return $admin === null
            ? 'Your session expired. Please try again.'
            : $auth->confirmPassword($admin, $data['current_password'] ?? null, $ip);
    }

    // --- Embed code: what the website has ---------------------------------

    /**
     * Sent by admin.js after a copy. The first copy of a form records what the
     * website has. While the page asks for new code, a copy records nothing: that
     * is what Mark as done is for. The fingerprint says which code the page
     * showed; if it is not the current one any more, nothing is recorded.
     */
    public static function embedCopied(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        return self::embedAction($c, $request, $response, $args, true);
    }

    /** The Mark as done button: the website has the code that the page showed. */
    public static function embedDone(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        return self::embedAction($c, $request, $response, $args, false);
    }

    /**
     * Answers with a status code for admin.js, and with a redirect and a message for
     * a normal form post.
     *
     * @param array<string, string> $args
     */
    private static function embedAction(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
        bool $onlyCopied
    ): ResponseInterface {
        $data = self::formData($request);
        $form = self::forms($c)->findById((int) ($args['id'] ?? 0));
        $error = null;
        $status = 204;
        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            [$status, $error] = [400, 'Your session expired. Please try again.'];
        } elseif ($form === null) {
            [$status, $error] = [404, 'That form no longer exists.'];
        } else {
            $url = self::installUrl($request);
            $record = EmbedStatus::recordFor($form, $url, (string) ($data['fingerprint'] ?? ''));
            if ($record === null) {
                [$status, $error] = [409, 'The code has changed since you opened this page. Copy the new code first.'];
            } elseif (!$onlyCopied || EmbedStatus::of($form, $url)->notice === EmbedStatus::NONE) {
                self::forms($c)->setEmbedCopied((int) $form['id'], $record);
            }
        }

        if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return $response->withStatus($status);
        }
        if ($error !== null) {
            self::flash($c)->error($error);
        } else {
            self::flash($c)->add('saved', 'Done. This page tells you when your website needs new code.');
        }

        return self::redirect($response, $form === null ? '/admin/forms' : '/admin/forms/' . (int) $form['id'] . '/edit');
    }

    // --- Active / paused --------------------------------------------------

    public static function enable(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        return self::setActive($c, $request, $response, $args, true);
    }

    /** Asks first: a paused form stops working on the website. */
    public static function disableConfirm(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        $form = self::forms($c)->findById((int) ($args['id'] ?? 0));
        if ($form === null) {
            self::flash($c)->error('That form no longer exists.');

            return self::redirect($response, '/admin/forms');
        }

        $from = ($request->getQueryParams()['from'] ?? '') === 'edit' ? 'edit' : '';

        return AdminView::renderPage($c, $response, 'form_disable_confirm', [
            'title'    => 'Pause form',
            'formId'   => (int) $form['id'],
            'formName' => (string) $form['name'],
            'from'     => $from,
            'back'     => self::cameFrom($from, (int) $form['id']),
        ], 'forms');
    }

    public static function disable(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        return self::setActive($c, $request, $response, $args, false);
    }

    private static function setActive(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
        bool $active
    ): ResponseInterface {
        $data = self::formData($request);
        $form = self::forms($c)->findById((int) ($args['id'] ?? 0));
        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            self::flash($c)->error('Your session expired. Please try again.');
        } elseif ($form === null) {
            self::flash($c)->error('That form no longer exists.');
        } else {
            self::forms($c)->setActive((int) $form['id'], $active);
            self::flash($c)->success('Form "' . $form['name'] . '" is ' . ($active ? 'active.' : 'paused.'));
        }

        return self::redirect(
            $response,
            $form === null ? '/admin/forms' : self::cameFrom((string) ($data['from'] ?? ''), (int) $form['id'])
        );
    }

    /** The page that a switch or button was on: the form's own page, or the list. */
    private static function cameFrom(string $from, int $formId): string
    {
        return $from === 'edit' ? '/admin/forms/' . $formId . '/edit' : '/admin/forms';
    }

    // --- Delete (cascades to submissions) ---------------------------------

    /**
     * Confirmation step: shows the form's name, its public key and the EXACT
     * number of submissions that deleting it will destroy (zero included). A
     * forged link to a non-existent form bounces back with an explanation.
     * Both active and disabled forms are deletable — the only gate is this
     * confirmation.
     */
    public static function deleteConfirm(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        $form = self::forms($c)->findById((int) ($args['id'] ?? 0));
        if ($form === null) {
            self::flash($c)->error('That form no longer exists.');

            return self::redirect($response, '/admin/forms');
        }

        return self::renderDeleteConfirm($c, $response, $form);
    }

    /**
     * Executes the cascade delete: submissions first (so the count is known),
     * then the form row. The form is re-resolved here regardless of what the
     * confirmation screen showed, so a forged POST for a vanished form simply
     * bounces back.
     */
    public static function delete(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        $data = self::formData($request);
        if (!self::csrf($c)->validate($data['_csrf'] ?? null)) {
            self::flash($c)->error('Your session expired. Please try again.');

            return self::redirect($response, '/admin/forms');
        }

        $form = self::forms($c)->findById((int) ($args['id'] ?? 0));
        if ($form === null) {
            self::flash($c)->error('That form no longer exists.');

            return self::redirect($response, '/admin/forms');
        }

        $id = (int) $form['id'];
        // Submissions first so the reported count reflects what was destroyed;
        // then the form row itself.
        $submissionsDeleted = self::submissions($c)->deleteAllForForm($id);
        self::forms($c)->deleteForm($id);
        self::turnstileFaults($c)->forget($id);

        self::flash($c)->success(sprintf(
            'Deleted form "%s" and its %d stored submission%s.',
            $form['name'],
            $submissionsDeleted,
            $submissionsDeleted === 1 ? '' : 's'
        ));

        return self::redirect($response, '/admin/forms');
    }

    /**
     * @param array<string, mixed> $form
     */
    private static function renderDeleteConfirm(
        ContainerInterface $c,
        ResponseInterface $response,
        array $form
    ): ResponseInterface {
        $id = (int) $form['id'];
        $count = self::submissions($c)->countFiltered(null, $id);

        return AdminView::renderPage($c, $response, 'form_delete_confirm', [
            'title'            => 'Delete form',
            'formId'           => $id,
            'formName'         => (string) $form['name'],
            'formKey'          => (string) $form['form_key'],
            'submissionCount'  => $count,
        ], 'forms');
    }

    // --- Input marshalling ------------------------------------------------

    /**
     * Pull and lightly shape the posted fields. Validation proper lives in
     * FormRepository; here we only split the origins textarea and coerce the
     * checkbox/number fields.
     *
     * @param array<string, mixed> $data
     * @return array{name: string, recipient: string, origins: array<int, string>,
     *               keepDays: int, allowNojs: bool, confetti: bool, owner: string, privacyUrl: string,
     *               consent: bool, consentLabel: string,
     *               tsOn: ?bool, tsSitekey: string, tsSecret: string}
     */
    private static function readInput(array $data): array
    {
        return [
            'name'          => (string) ($data['name'] ?? ''),
            'recipient'     => (string) ($data['recipient'] ?? ''),
            'origins'       => self::splitOrigins((string) ($data['origins'] ?? '')),
            // 0, which the repository refuses, for anything but a whole number.
            'keepDays'      => ctype_digit($days = trim((string) ($data['retention_days'] ?? ''))) ? (int) $days : 0,
            'allowNojs'     => isset($data['allow_nojs']),
            'confetti'      => isset($data['confetti']),
            'owner'         => (string) ($data['website_owner'] ?? ''),
            'privacyUrl'    => (string) ($data['privacy_url'] ?? ''),
            'consent'       => isset($data['consent']),
            'consentLabel'  => (string) ($data['consent_label'] ?? ''),
            // Null when the page was opened before the switch existed.
            'tsOn'          => isset($data['turnstile_on']) ? $data['turnstile_on'] === '1' : null,
            'tsSitekey'     => (string) ($data['turnstile_sitekey'] ?? ''),
            'tsSecret'      => (string) ($data['turnstile_secret'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $input From readInput().
     * @param array<int, string>   $origins
     *
     * @throws InvalidArgumentException if a value cannot be used.
     */
    private static function privacy(array $input, array $origins, string $savedUrl): PrivacySettings
    {
        return PrivacySettings::fromInput(
            $input['owner'],
            $input['privacyUrl'],
            $input['consent'],
            $input['consentLabel'],
            $origins,
            $savedUrl
        );
    }

    /**
     * Split a one-per-line origins textarea into a trimmed, non-empty list.
     *
     * @return array<int, string>
     */
    private static function splitOrigins(string $raw): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $origins = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $origins[] = $line;
            }
        }

        return $origins;
    }

    /**
     * The Turnstile switch and keys to store. A blank secret keeps the stored one,
     * because the field never shows it. Turning the switch off keeps the keys;
     * clearing the site key as well deletes both.
     *
     * @param array<string, mixed> $input From readInput().
     *
     * @return array{on: bool, sitekey: ?string, secret: ?string}
     *
     * @throws InvalidArgumentException when it is on without both keys.
     */
    private static function resolveTurnstile(array $input, ?string $savedSecret): array
    {
        $sitekey = trim($input['tsSitekey']);
        $typed = trim($input['tsSecret']);
        $on = $input['tsOn'] ?? ($sitekey !== '' || $typed !== '');

        if ($sitekey === '' && $typed === '' && !$on) {
            return ['on' => false, 'sitekey' => null, 'secret' => null];
        }
        $secret = $typed !== '' ? $typed : (string) $savedSecret;
        if ($on && ($sitekey === '' || $secret === '')) {
            throw new InvalidArgumentException(
                'Turnstile needs both a site key and a secret key. Enter both, or turn it off.'
            );
        }

        return ['on' => $on, 'sitekey' => $sitekey === '' ? null : $sitekey, 'secret' => $secret === '' ? null : $secret];
    }

    // --- View-var builders ------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private static function blankFormVars(ContainerInterface $c): array
    {
        return [
            'title'             => 'New form',
            'isNew'             => true,
            'formId'            => null,
            'formKey'           => null,
            'name'              => '',
            'recipient'         => '',
            'origins'           => '',
            'keepDays'          => (string) FormRepository::KEEP_DAYS_DEFAULT,
            'isActive'          => true,
            'allowNojs'         => false,
            'confetti'          => false,
            'owner'             => '',
            'privacyUrl'        => '',
            'consent'           => false,
            'consentLabel'      => '',
            'turnstileOn'       => false,
            'turnstileSitekey'  => '',
            'turnstileSecretSet' => false,
            'error'             => '',
        ];
    }

    /**
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private static function formVars(ContainerInterface $c, array $form): array
    {
        return [
            'title'             => (string) $form['name'],
            'savedName'         => (string) $form['name'],
            'isNew'             => false,
            'formId'            => (int) $form['id'],
            'formKey'           => (string) $form['form_key'],
            'name'              => (string) $form['name'],
            'recipient'         => (string) $form['recipient_email'],
            'origins'           => implode("\n", $form['allowed_origins']),
            'keepDays'          => (string) $form['retention_days'],
            'isActive'          => (int) $form['is_active'] === 1,
            'allowNojs'         => (int) $form['allow_nojs'] === 1,
            'confetti'          => $form['confetti'] === 1,
            'owner'             => (string) $form['website_owner'],
            'privacyUrl'        => (string) $form['privacy_url'],
            'consent'           => $form['consent'] === 1,
            'consentLabel'      => (string) $form['consent_label'],
            'turnstileOn'       => TurnstileKeys::on($form),
            'turnstileSitekey'  => (string) ($form['turnstile_sitekey'] ?? ''),
            'turnstileSecretSet' => ($form['turnstile_secret'] ?? null) !== null,
            'turnstileFault'    => self::turnstileFault($c, $form),
            'error'             => '',
        ];
    }

    /**
     * Re-render the edit form after a validation failure, preserving the
     * submitted values and showing the message inline. With $keepSecret a
     * Turnstile secret that was just typed comes back too: when only the password was
     * wrong, nothing else should have to be typed again. A stored one never does.
     *
     * @param array<string, mixed>|null $form Existing form on edit, null on create.
     * @param array<string, mixed>      $data Raw posted data.
     */
    private static function renderInvalid(
        ContainerInterface $c,
        ServerRequestInterface $request,
        ResponseInterface $response,
        ?array $form,
        array $data,
        string $message,
        int $status,
        bool $keepSecret = false
    ): ResponseInterface {
        $vars = [
            'title'              => $form === null ? 'New form' : (string) $form['name'],
            'savedName'          => (string) ($form['name'] ?? ''),
            'isNew'              => $form === null,
            'formId'             => $form === null ? null : (int) $form['id'],
            'formKey'            => $form === null ? null : (string) $form['form_key'],
            'name'               => (string) ($data['name'] ?? ''),
            'recipient'          => (string) ($data['recipient'] ?? ''),
            'origins'            => (string) ($data['origins'] ?? ''),
            'keepDays'           => (string) ($data['retention_days'] ?? ''),
            'isActive'           => $form === null || (int) $form['is_active'] === 1,
            'allowNojs'          => isset($data['allow_nojs']),
            'confetti'           => isset($data['confetti']),
            'owner'              => (string) ($data['website_owner'] ?? ''),
            'privacyUrl'         => (string) ($data['privacy_url'] ?? ''),
            'consent'            => isset($data['consent']),
            'consentLabel'       => (string) ($data['consent_label'] ?? ''),
            'turnstileOn'        => ($data['turnstile_on'] ?? '') === '1',
            'turnstileSitekey'   => (string) ($data['turnstile_sitekey'] ?? ''),
            'typedSecret'        => $keepSecret ? (string) ($data['turnstile_secret'] ?? '') : '',
            'askPassword'        => $form !== null && self::recipientChanges($form, $data),
            'turnstileSecretSet' => $form !== null && ($form['turnstile_secret'] ?? null) !== null,
            'turnstileFault'     => $form === null ? null : self::turnstileFault($c, $form),
            'error'              => $message,
        ];
        // The embed panel only renders for an existing form (it needs a key).
        $vars += $form === null ? [] : ['unsaved' => true] + self::embedVars($form, self::installUrl($request));

        return AdminView::renderPage($c, $response, 'form_edit', $vars, 'forms', $status);
    }

    /**
     * The installation's base URL (scheme://host[:port], no trailing path),
     * derived from the current request. Returned empty when the request carries
     * no host, so the embed panel degrades to a hint rather than a broken URL.
     */
    private static function installUrl(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $host = $uri->getHost();
        if ($host === '') {
            return '';
        }

        $scheme = $uri->getScheme() !== '' ? $uri->getScheme() : 'https';
        $authority = $host;
        $port = $uri->getPort();
        $isDefault = ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443);
        if ($port !== null && !$isDefault) {
            $authority .= ':' . $port;
        }

        return $scheme . '://' . $authority;
    }

    /**
     * The embed code for a saved form, as saved, and what is known about the
     * code on the website. The code is empty without a known address.
     *
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private static function embedVars(array $form, string $installUrl): array
    {
        $status = EmbedStatus::of($form, $installUrl);
        $websiteUrl = $status->copiedUrl === '' ? $installUrl : $status->copiedUrl;

        return [
            'installUrl'  => $installUrl,
            'snippet'     => $installUrl === '' ? '' : EmbedCode::forForm($form, $installUrl),
            // The same for the address that the website uses, for the bar.
            'websiteSnippet' => $installUrl === '' ? '' : EmbedCode::forForm($form, $websiteUrl),
            'aiInstructions' => $installUrl === '' ? '' : AiInstructions::forForm($form, $installUrl),
            'embedFingerprint' => $installUrl === '' ? '' : EmbedStatus::fingerprint($form, $installUrl),
            'embedStatus' => $status,
            // As saved, for admin.js to compare with what is being typed.
            'savedSettings' => [
                'fields' => [
                    'name'              => (string) $form['name'],
                    'recipient'         => (string) $form['recipient_email'],
                    'origins'           => implode("\n", $form['allowed_origins']),
                    'retention_days'    => (string) $form['retention_days'],
                    'allow_nojs'        => $form['allow_nojs'] === 1,
                    'confetti'          => $form['confetti'] === 1,
                    'website_owner'     => (string) $form['website_owner'],
                    'privacy_url'       => (string) $form['privacy_url'],
                    'consent'           => $form['consent'] === 1,
                    'consent_label'     => (string) $form['consent_label'],
                    'turnstile_on'      => TurnstileKeys::on($form),
                    'turnstile_sitekey' => (string) $form['turnstile_sitekey'],
                    'turnstile_secret'  => '',
                ],
                'code'        => array_values(EmbedCode::settings($form)),
                'website'     => array_values(EmbedStatus::copiedSettings($form) ?? []),
                'consentText' => PrivacySettings::defaultConsentText('%owner%'),
            ],
        ];
    }

    /**
     * Why Turnstile is not protecting this form, or null when nothing is known
     * to be wrong.
     *
     * @param array<string, mixed> $form
     */
    private static function turnstileFault(ContainerInterface $c, array $form): ?string
    {
        if (!TurnstileKeys::on($form)) {
            return null;
        }
        // Mid-upgrade the table may lack a column; the dashboard says so then.
        try {
            return self::turnstileFaults($c)->current((int) $form['id'])?->fault();
        } catch (PDOException) {
            return null;
        }
    }

    // --- Container accessors & tiny helpers -------------------------------

    private static function forms(ContainerInterface $c): FormRepository
    {
        /** @var FormRepository $r */
        $r = $c->get(FormRepository::class);

        return $r;
    }

    private static function submissions(ContainerInterface $c): SubmissionRepository
    {
        /** @var SubmissionRepository $r */
        $r = $c->get(SubmissionRepository::class);

        return $r;
    }

    private static function turnstileKeys(ContainerInterface $c): TurnstileKeys
    {
        /** @var TurnstileKeys $k */
        $k = $c->get(TurnstileKeys::class);

        return $k;
    }

    private static function turnstileFaults(ContainerInterface $c): TurnstileFaults
    {
        /** @var TurnstileFaults $f */
        $f = $c->get(TurnstileFaults::class);

        return $f;
    }

    private static function csrf(ContainerInterface $c): Csrf
    {
        /** @var Csrf $s */
        $s = $c->get(Csrf::class);

        return $s;
    }

    private static function flash(ContainerInterface $c): Flash
    {
        /** @var Flash $f */
        $f = $c->get(Flash::class);

        return $f;
    }

    /**
     * @return array<string, mixed>
     */
    private static function formData(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }

        parse_str((string) $request->getBody(), $data);

        return $data;
    }

    private static function redirect(ResponseInterface $response, string $location): ResponseInterface
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }
}
