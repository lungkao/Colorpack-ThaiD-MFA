<?php
/**
 * @package     Colorpack ThaiD MFA
 * @subpackage  plg_multifactorauth_colorpack_thaid
 * @copyright   (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * @license     GNU General Public License version 2 or later
 *
 * Adds "ThaiD" as a native Joomla Multi-factor Authentication method
 * (Joomla 4.2+, 5.x, 6.x). It sits next to TOTP / Passkey / YubiKey /
 * backup codes, so users always keep a fallback.
 *
 * Flow (login):
 *   captive page ──button──▶ callback.callback&cpthaid_action=start   (this client's session)
 *        ▲                          │ seals state, remembers session nonce
 *        │                          ▼
 *        │                     ThaiD (scan face / PIN in ThaiD app)
 *        │                          │
 *        │                          ▼
 *        │   site callback.callback?code&state  (may be a different session — stateless)
 *        │        verifies id_token, issues sealed single-use ticket
 *        └──── redirect back to captive with ?cpthaid_ticket=… → auto-submit → onUserMultifactorValidate
 */

namespace Colorpack\Plugin\Multifactorauth\ColorpackThaid\Extension;

\defined('_JEXEC') or die;

use Colorpack\ThaiD\Cache\FileCache;
use Colorpack\ThaiD\Config;
use Colorpack\ThaiD\Crypto\Base64Url;
use Colorpack\ThaiD\Crypto\IdentityHasher;
use Colorpack\ThaiD\Crypto\Sealer;
use Colorpack\ThaiD\Exception\ThaiDException;
use Colorpack\ThaiD\Http\CurlHttpClient;
use Colorpack\ThaiD\ThaiDClient;
use Colorpack\ThaiD\Tickets;
use Joomla\CMS\Event\MultiFactor\Callback;
use Joomla\CMS\Event\MultiFactor\Captive;
use Joomla\CMS\Event\MultiFactor\GetMethod;
use Joomla\CMS\Event\MultiFactor\GetSetup;
use Joomla\CMS\Event\MultiFactor\SaveSetup;
use Joomla\CMS\Event\MultiFactor\Validate;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Users\Administrator\DataShape\CaptiveRenderOptions;
use Joomla\Component\Users\Administrator\DataShape\MethodDescriptor;
use Joomla\Component\Users\Administrator\DataShape\SetupRenderOptions;
use Joomla\Event\SubscriberInterface;

require_once \dirname(__DIR__, 2) . '/lib/autoload.php';

final class ColorpackThaid extends CMSPlugin implements SubscriberInterface
{
    const METHOD      = 'colorpack_thaid';
    const SESSION_KEY = 'plg_multifactorauth_colorpack_thaid.binding';
    const LOG_CAT     = 'plg_multifactorauth_colorpack_thaid';
    const PARAM_TICKET = 'cpthaid_ticket';
    const PARAM_ERROR  = 'cpthaid_error';

    /** @var bool */
    protected $autoloadLanguage = true;

    /** @var array{client:ThaiDClient,tickets:Tickets}|null */
    private $core;

    public static function getSubscribedEvents(): array
    {
        return [
            'onUserMultifactorGetMethod' => 'onUserMultifactorGetMethod',
            'onUserMultifactorCaptive'   => 'onUserMultifactorCaptive',
            'onUserMultifactorGetSetup'  => 'onUserMultifactorGetSetup',
            'onUserMultifactorSaveSetup' => 'onUserMultifactorSaveSetup',
            'onUserMultifactorValidate'  => 'onUserMultifactorValidate',
            'onUserMultifactorCallback'  => 'onUserMultifactorCallback',
        ];
    }

    // =====================================================================
    // Method descriptor
    // =====================================================================

    public function onUserMultifactorGetMethod(GetMethod $event): void
    {
        if (!$this->isConfigured()) {
            return; // don't offer a method that can't work
        }
        $event->addResult(new MethodDescriptor([
            'name'               => self::METHOD,
            'display'            => Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_LBL_DISPLAYEDAS'),
            'shortinfo'          => Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_LBL_SHORTINFO'),
            'image'              => 'media/plg_multifactorauth_colorpack_thaid/images/thaid-mfa.svg',
            'allowMultiple'      => false, // one person ↔ one account
            'allowEntryBatching' => false,
        ]));
    }

    // =====================================================================
    // Login (captive page + validation)
    // =====================================================================

    public function onUserMultifactorCaptive(Captive $event): void
    {
        $record = $event->getArgument('record');
        if (!$record || $record->method !== self::METHOD) {
            return;
        }

        $ticket = $this->inputTicket();
        $error  = $this->getApplication()->getInput()->getCmd(self::PARAM_ERROR, '');

        if ($ticket !== '') {
            // Came back from ThaiD: hand the ticket to Joomla's validate step.
            $html = '<input type="hidden" name="code" value="' . $this->e($ticket) . '">'
                . '<p class="cpthaid-msg">' . Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_MSG_VERIFIED_CONTINUE') . '</p>'
                . '<button type="submit" class="btn btn-primary btn-lg w-100" id="cpthaid-continue">'
                . Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_BTN_CONTINUE') . '</button>'
                . '<script>(function(){var b=document.getElementById("cpthaid-continue");'
                . 'var f=b&&b.closest("form");if(f){f.submit();}})();</script>';
        } else {
            $html = ($error !== '' ? $this->errorBox($error) : '')
                . $this->startButton('login', (int) $record->id, 'PLG_MULTIFACTORAUTH_COLORPACK_THAID_BTN_VERIFY');
        }

        $event->addResult(new CaptiveRenderOptions([
            'pre_message'        => Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_LBL_CAPTIVE_PRE'),
            'field_type'         => 'custom',
            'html'               => $html,
            'hide_submit'        => true,
            'allowEntryBatching' => false,
        ]));
    }

    public function onUserMultifactorValidate(Validate $event): void
    {
        $record = $event->getArgument('record');
        $user   = $event->getArgument('user');
        if (!$record || $record->method !== self::METHOD) {
            return;
        }

        $ok = false;
        try {
            $opts = $this->options($record);
            if (empty($opts['pid_hash']) || (int) $record->user_id !== (int) $user->id) {
                throw new ThaiDException(ThaiDException::MISMATCH, 'Record not bound or not owned by user');
            }
            $data = $this->redeem((string) $event->getArgument('code'), 'login', (int) $user->id, (int) $record->id);
            if (!hash_equals((string) $opts['pid_hash'], (string) $data['ph'])) {
                throw new ThaiDException(ThaiDException::MISMATCH, 'Verified person differs from bound person');
            }
            $ok = true;
            $this->log(Log::INFO, 'MFA success user=' . (int) $user->id);
        } catch (ThaiDException $e) {
            $this->log(Log::WARNING, 'MFA failed user=' . (int) $user->id . ' code=' . $e->getErrorCode() . ' ' . $e->getMessage());
            $this->getApplication()->enqueueMessage($this->errorText($e->getErrorCode()), 'error');
        }

        $event->addResult($ok);
    }

    // =====================================================================
    // Enrolment (bind the Joomla account to a ThaiD identity)
    // =====================================================================

    public function onUserMultifactorGetSetup(GetSetup $event): void
    {
        $record = $event->getArgument('record');
        if (!$record || $record->method !== self::METHOD) {
            return;
        }

        $opts   = $this->options($record);
        $ticket = $this->inputTicket();
        $error  = $this->getApplication()->getInput()->getCmd(self::PARAM_ERROR, '');
        $hidden = [];
        $html   = $error !== '' ? $this->errorBox($error) : '';
        $canSave = !empty($opts['pid_hash']);

        if ($ticket !== '') {
            // Preview only — the ticket is consumed in onUserMultifactorSaveSetup.
            try {
                $preview = $this->core()['tickets']->redeem($ticket, ['purpose' => 'setup']);
                $html .= '<div class="alert alert-success">'
                    . Text::sprintf('PLG_MULTIFACTORAUTH_COLORPACK_THAID_MSG_SETUP_VERIFIED', $this->e($preview['dn'] ?: '-'), $this->e($preview['pm']))
                    . '</div>';
                $hidden[self::PARAM_TICKET] = $ticket;
                $canSave = true;
            } catch (ThaiDException $e) {
                $html .= $this->errorBox($e->getErrorCode());
            }
        } elseif ($canSave) {
            $html .= '<table class="table"><tbody>'
                . '<tr><th>' . Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_LBL_BOUND_ID') . '</th><td><code>' . $this->e($opts['pid_masked'] ?? '') . '</code></td></tr>'
                . (!empty($opts['display_name']) ? '<tr><th>' . Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_LBL_NAME') . '</th><td>' . $this->e($opts['display_name']) . '</td></tr>' : '')
                . '<tr><th>' . Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_LBL_BOUND_AT') . '</th><td>' . $this->e(isset($opts['bound_at']) ? gmdate('Y-m-d H:i', (int) $opts['bound_at']) . ' UTC' : '-') . '</td></tr>'
                . '</tbody></table>'
                . $this->startButton('setup', (int) $record->id, 'PLG_MULTIFACTORAUTH_COLORPACK_THAID_BTN_REBIND', 'btn-outline-secondary');
        } else {
            $html .= '<p>' . Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_MSG_SETUP_INTRO') . '</p>'
                . $this->startButton('setup', (int) $record->id, 'PLG_MULTIFACTORAUTH_COLORPACK_THAID_BTN_BIND');
        }

        $event->addResult(new SetupRenderOptions([
            'default_title' => Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_LBL_DISPLAYEDAS'),
            'pre_message'   => Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_LBL_SETUP_PRE'),
            'field_type'    => 'custom',
            'html'          => $html,
            'hidden_data'   => $hidden,
            'show_submit'   => $canSave,
        ]));
    }

    public function onUserMultifactorSaveSetup(SaveSetup $event): void
    {
        $record = $event->getArgument('record');
        $input  = $event->getArgument('input');
        if (!$record || $record->method !== self::METHOD) {
            return;
        }

        $opts   = $this->options($record);
        $ticket = (string) $input->get(self::PARAM_TICKET, '', 'raw');
        $me     = (int) $this->getApplication()->getIdentity()->id;

        if ($ticket === '') {
            if (!empty($opts['pid_hash'])) {
                $event->addResult($opts); // title change only
                return;
            }
            throw new \RuntimeException(Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_ERR_NOT_VERIFIED'));
        }

        // Only the account owner can bind their own face/ID to the account.
        if ((int) $record->user_id !== 0 && (int) $record->user_id !== $me) {
            throw new \RuntimeException(Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_ERR_OWNER_ONLY'));
        }

        try {
            $data = $this->redeem($ticket, 'setup', $me, (int) $record->id);
        } catch (ThaiDException $e) {
            $this->log(Log::WARNING, 'Setup failed user=' . $me . ' code=' . $e->getErrorCode() . ' ' . $e->getMessage());
            throw new \RuntimeException($this->errorText($e->getErrorCode()));
        }

        $this->log(Log::INFO, 'Bound ThaiD to user=' . $me);
        $event->addResult([
            'v'            => 1,
            'pid_hash'     => $data['ph'],
            'pid_masked'   => $data['pm'],
            'ial'          => $data['ial'],
            'display_name' => $this->params->get('store_display_name', 0) ? (string) $data['dn'] : '',
            'bound_at'     => time(),
        ]);
    }

    // =====================================================================
    // Redirect handling (start + return from ThaiD)
    // =====================================================================

    public function onUserMultifactorCallback(Callback $event): void
    {
        if ($event->getArgument('method') !== self::METHOD) {
            return;
        }
        $app   = $this->getApplication();
        $input = $app->getInput();

        if ($input->getCmd('cpthaid_action', '') === 'start') {
            $this->startFlow();
        } else {
            $this->finishFlow();
        }
        $app->close();
    }

    private function startFlow(): void
    {
        $app   = $this->getApplication();
        $input = $app->getInput();

        if (!Session::checkToken('get')) {
            $app->enqueueMessage(Text::_('JINVALID_TOKEN'), 'error');
            $app->redirect(Uri::base());
            return;
        }
        $user = $app->getIdentity();
        if (!$user || $user->guest) {
            $app->redirect(Uri::base());
            return;
        }

        $purpose = $input->getCmd('purpose', 'login') === 'setup' ? 'setup' : 'login';
        $ret = '';
        try {
            $ret = Base64Url::decode($input->get('ret', '', 'raw'));
        } catch (\InvalidArgumentException $e) {
        }
        if ($ret === '' || !Uri::isInternal($ret)) {
            $ret = Uri::base();
        }
        $ret = $this->stripParams($ret);

        $binding = Tickets::newSessionBinding();
        $app->getSession()->set(self::SESSION_KEY, $binding['hash']);

        try {
            $url = $this->core()['client']->createAuthorizationUrl([
                'purpose' => $purpose,
                'uid'     => (int) $user->id,
                'rid'     => $input->getInt('rid', 0),
                'ret'     => $ret,
                'sn'      => $binding['raw'],
            ]);
        } catch (ThaiDException $e) {
            $this->log(Log::ERROR, 'Start failed: ' . $e->getMessage());
            $app->redirect($this->addParam($ret, self::PARAM_ERROR, $e->getErrorCode()));
            return;
        }
        $app->redirect($url);
    }

    private function finishFlow(): void
    {
        $app   = $this->getApplication();
        $input = $app->getInput();
        $query = [
            'code'  => (string) $input->get('code', '', 'raw'),
            'state' => (string) $input->get('state', '', 'raw'),
            'error' => (string) $input->get('error', '', 'raw'),
        ];

        try {
            $core   = $this->core();
            $result = $core['client']->completeAuthorization($query);
            $ticket = $core['tickets']->issue($result['identity'], $result['context']);
            $ret    = $this->safeReturn($result['context']['ret'] ?? '');
            $app->redirect($this->addParam($ret, self::PARAM_TICKET, $ticket));
        } catch (ThaiDException $e) {
            $this->log($e->getErrorCode() === ThaiDException::PROVIDER_ERROR ? Log::INFO : Log::WARNING,
                'Callback failed code=' . $e->getErrorCode() . ' ' . $e->getMessage());
            $ctx = $this->core ? $this->core['client']->peekContext($query['state']) : null;
            $ret = $this->safeReturn($ctx['ret'] ?? '');
            $app->redirect($this->addParam($ret, self::PARAM_ERROR, $e->getErrorCode()));
        }
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /**
     * Opens the ticket, checks it belongs to this user + record + purpose,
     * and burns the session binding so it can't be used twice.
     *
     * @return array<string,mixed>
     */
    private function redeem(string $ticket, string $purpose, int $uid, int $rid): array
    {
        $session = $this->getApplication()->getSession();
        $stored  = $session->get(self::SESSION_KEY, null);
        $session->remove(self::SESSION_KEY); // single use, whatever happens next

        $data = $this->core()['tickets']->redeem($ticket, ['purpose' => $purpose, 'uid' => $uid, 'rid' => $rid]);
        if (!Tickets::checkSessionBinding((string) ($data['ctx']['sn'] ?? ''), is_string($stored) ? $stored : null)) {
            throw new ThaiDException(ThaiDException::TICKET_INVALID, 'Ticket not bound to this session or already used');
        }
        return $data;
    }

    /** @return array{client:ThaiDClient,tickets:Tickets} */
    private function core(): array
    {
        if ($this->core) {
            return $this->core;
        }
        $p   = $this->params;
        $env = $p->get('environment', 'production');
        $issuer = $env === 'sandbox' ? Config::ISSUER_SANDBOX
            : ($env === 'custom' ? trim((string) $p->get('issuer_custom', '')) : Config::ISSUER_PRODUCTION);

        $config = Config::fromArray([
            'issuer'          => $issuer,
            'discoveryUrl'    => trim((string) $p->get('discovery_url', '')),
            'clientId'        => trim((string) $p->get('client_id', '')),
            'clientSecret'    => trim((string) $p->get('client_secret', '')),
            'redirectUri'     => $this->redirectUri(),
            'scope'           => trim((string) $p->get('scope', 'openid pid')),
            'tokenAuthMethod' => $p->get('token_auth_method', 'client_secret_basic'),
            'usePkce'         => (bool) $p->get('use_pkce', 1),
            'useNonce'        => (bool) $p->get('use_nonce', 1),
            'bindingClaim'    => trim((string) $p->get('binding_claim', 'pid')),
            'ialClaim'        => trim((string) $p->get('ial_claim', 'ial')),
            'minIal'          => trim((string) $p->get('min_ial', '')),
            'revokeAfterUse'  => (bool) $p->get('revoke_after_use', 1),
            'apiKey'          => trim((string) $p->get('api_key', '')),
            'apiKeyHeader'    => trim((string) $p->get('api_key_header', '')),
        ]);

        // Key material: dedicated pepper if set, else the site's own secret.
        // NOTE: changing it later invalidates existing bindings (users re-bind).
        $secret = trim((string) $p->get('pepper', '')) ?: (string) $this->getApplication()->get('secret');
        $secret = hash('sha512', 'colorpack-thaid|' . $secret);

        $logger = function ($level, $msg) {
            $this->log($level === 'warning' ? Log::WARNING : Log::DEBUG, $msg);
        };
        $client = new ThaiDClient(
            $config,
            new CurlHttpClient((int) $p->get('http_timeout', 15)),
            new FileCache(JPATH_SITE . '/cache/plg_multifactorauth_colorpack_thaid'),
            new Sealer($secret),
            $logger
        );

        return $this->core = [
            'client'  => $client,
            'tickets' => new Tickets(new Sealer($secret), new IdentityHasher($secret), $config->ticketTtl),
        ];
    }

    private function isConfigured(): bool
    {
        return trim((string) $this->params->get('client_id', '')) !== ''
            && trim((string) $this->params->get('client_secret', '')) !== '';
    }

    private function redirectUri(): string
    {
        $custom = trim((string) $this->params->get('redirect_uri', ''));
        return $custom !== '' ? $custom : self::defaultRedirectUri();
    }

    /** The callback URL for this site (also shown with a copy button in the plugin settings). */
    public static function defaultRedirectUri(): string
    {
        return Uri::root() . 'index.php?option=com_users&task=callback.callback&method=' . self::METHOD;
    }

    private function startButton(string $purpose, int $rid, string $labelKey, string $btnClass = 'btn-primary'): string
    {
        $current = $this->stripParams(Uri::getInstance()->toString());
        $url = Uri::base() . 'index.php?' . http_build_query([
            'option'         => 'com_users',
            'task'           => 'callback.callback',
            'method'         => self::METHOD,
            'cpthaid_action' => 'start',
            'purpose'        => $purpose,
            'rid'            => $rid,
            'ret'            => Base64Url::encode($current),
            Session::getFormToken() => 1,
        ], '', '&amp;');

        return '<div class="cpthaid-start my-3">'
            . '<a class="btn ' . $btnClass . ' btn-lg w-100" href="' . $url . '">'
            . '<span class="icon-user-check" aria-hidden="true"></span> ' . Text::_($labelKey) . '</a>'
            . '<p class="small text-muted mt-2">' . Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_MSG_HOWTO') . '</p>'
            . '</div>';
    }

    private function errorBox(string $code): string
    {
        return '<div class="alert alert-warning" role="alert">' . $this->e($this->errorText($code)) . '</div>';
    }

    private function errorText(string $code): string
    {
        $key = 'PLG_MULTIFACTORAUTH_COLORPACK_THAID_ERR_' . strtoupper(preg_replace('/[^a-z_]/', '', $code));
        $txt = Text::_($key);
        return $txt === $key ? Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_ERR_GENERIC') : $txt;
    }

    private function inputTicket(): string
    {
        $t = (string) $this->getApplication()->getInput()->get(self::PARAM_TICKET, '', 'raw');
        return preg_match('/^[A-Za-z0-9_-]{40,4096}$/', $t) ? $t : '';
    }

    /** @return array<string,mixed> */
    private function options($record): array
    {
        $o = $record->options ?? [];
        if (is_string($o)) {
            $o = json_decode($o, true);
        }
        return is_array($o) ? $o : [];
    }

    private function safeReturn(string $ret): string
    {
        return ($ret !== '' && Uri::isInternal($ret)) ? $ret : Uri::root();
    }

    private function stripParams(string $url): string
    {
        $u = new Uri($url);
        $u->delVar(self::PARAM_TICKET);
        $u->delVar(self::PARAM_ERROR);
        return $u->toString();
    }

    private function addParam(string $url, string $name, string $value): string
    {
        $u = new Uri($url);
        $u->setVar($name, $value);
        return $u->toString();
    }

    private function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }

    private function log(int $priority, string $message): void
    {
        static $registered = false;
        if (!$this->params->get('debug', 0) && $priority > Log::WARNING) {
            return; // info/debug only when debug is on
        }
        if (!$registered) {
            Log::addLogger(['text_file' => 'plg_multifactorauth_colorpack_thaid.log.php'], Log::ALL, [self::LOG_CAT]);
            $registered = true;
        }
        Log::add($message, $priority, self::LOG_CAT);
    }
}
