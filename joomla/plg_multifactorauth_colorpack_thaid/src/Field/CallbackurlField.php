<?php
/**
 * @package     Colorpack ThaiD MFA
 * @subpackage  plg_multifactorauth_colorpack_thaid
 * @copyright   (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * @license     GNU General Public License version 2 or later
 *
 * Shows this site's real callback URL (the one to register with DOPA)
 * with a one-click copy button, so nobody has to type the domain by hand.
 */

namespace Colorpack\Plugin\Multifactorauth\ColorpackThaid\Field;

\defined('_JEXEC') or die;

use Colorpack\Plugin\Multifactorauth\ColorpackThaid\Extension\ColorpackThaid;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;

class CallbackurlField extends FormField
{
    /** @var string */
    protected $type = 'Callbackurl';

    protected function getInput()
    {
        $custom = trim((string) $this->form->getValue('redirect_uri', 'params', ''));
        $url    = $custom !== '' ? $custom : ColorpackThaid::defaultRedirectUri();
        $id     = $this->id . '_url';
        $esc    = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

        $copy   = htmlspecialchars(Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_BTN_COPY'), ENT_QUOTES, 'UTF-8');
        $copied = htmlspecialchars(Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_BTN_COPIED'), ENT_QUOTES, 'UTF-8');

        $html = '<div class="input-group">'
            . '<input type="text" class="form-control font-monospace" id="' . $id . '" value="' . $esc . '" readonly'
            . ' onfocus="this.select()" aria-label="Callback URL">'
            . '<button type="button" class="btn btn-primary" data-cpthaid-copy="' . $id . '"'
            . ' data-copied="' . $copied . '"><span class="icon-copy" aria-hidden="true"></span> ' . $copy . '</button>'
            . '</div>'
            . '<div class="form-text">' . Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_NOTE_CALLBACK_HELP') . '</div>';

        if (stripos($url, 'https://') !== 0) {
            $html .= '<div class="alert alert-warning mt-2 mb-0">'
                . Text::_('PLG_MULTIFACTORAUTH_COLORPACK_THAID_NOTE_CALLBACK_NOT_HTTPS') . '</div>';
        }

        $html .= <<<'JS'
<script>
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-cpthaid-copy]');
  if (!b) { return; }
  var input = document.getElementById(b.getAttribute('data-cpthaid-copy'));
  var label = b.innerHTML;
  var done = function () {
    b.textContent = b.getAttribute('data-copied');
    b.classList.replace('btn-primary', 'btn-success');
    setTimeout(function () { b.innerHTML = label; b.classList.replace('btn-success', 'btn-primary'); }, 2000);
  };
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(input.value).then(done);
  } else {
    input.select(); document.execCommand('copy'); done();
  }
});
</script>
JS;

        return $html;
    }
}
