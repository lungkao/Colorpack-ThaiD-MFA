<?php

/**
 * Settings-screen language switch (Colorpack design standard §5).
 *
 * Put it first in the first fieldset:
 *   <field name="colorpack_lang" type="colorpacklang" addfieldprefix="Colorpack\Plugin\Multifactorauth\ColorpackThaid\Field"
 *          extension="plg_system_x" paths="administrator,plugins/system/x" hiddenLabel="true" />
 *
 * @copyright   (C) 2026 COLORPACK CREATION CO., LTD. <https://colorpack.co.th/>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Colorpack\Plugin\Multifactorauth\ColorpackThaid\Field;

use Colorpack\Plugin\Multifactorauth\ColorpackThaid\Helper\ColorpackLang;
use Joomla\CMS\Form\FormField;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class ColorpacklangField extends FormField
{
    /** @var string */
    protected $type = 'Colorpacklang';

    public function setup(\SimpleXMLElement $element, $value, $group = null)
    {
        $result = parent::setup($element, $value, $group);
        $paths  = array_filter(array_map('trim', explode(',', (string) $element['paths'])), 'strlen');

        // Fields are set up before any label of the form is printed, so the labels follow the switch.
        ColorpackLang::apply((string) $element['extension'], $paths ?: ['administrator']);

        return $result;
    }

    protected function getInput()
    {
        return '<div class="cp-lang-row" style="display:flex;justify-content:flex-end">' . ColorpackLang::switchHtml() . '</div>';
    }

    protected function getLabel()
    {
        return '';
    }
}
