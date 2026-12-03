<?php

/**
 * Colorpack language switch — Colorpack design standard §5.
 *
 * Shows this extension's own screens in Thai or English without changing the language of
 * Joomla's back end. The choice is shared by every Colorpack extension (cookie "colorpack_lang"),
 * kept for a year, and strings the chosen language lacks fall back to what is already loaded.
 *
 * @copyright   (C) 2026 COLORPACK CREATION CO., LTD. <https://colorpack.co.th/>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Colorpack\Plugin\Multifactorauth\ColorpackThaid\Helper;

use Joomla\CMS\Factory;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\CMS\Uri\Uri;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

final class ColorpackLang
{
    /** tag => [button label, native name, html lang] — labels are never translated. */
    public const TAGS = [
        'th-TH' => ['ไทย', 'ภาษาไทย', 'th'],
        'en-GB' => ['EN', 'English', 'en'],
    ];

    public const COOKIE = 'colorpack_lang';

    /** Query parameter used by the switch links (works without JavaScript). */
    public const PARAM = 'colorpack_lang';

    /** @var bool */
    private static $styled = false;

    /** @var bool */
    private static $toolbar = false;

    /** A whitelisted tag ("th", "th_TH", "TH-th" accepted) or null. */
    public static function normalize($tag): ?string
    {
        if (!\is_string($tag) || trim($tag) === '') {
            return null;
        }

        $key = strtolower(str_replace('_', '-', trim($tag)));

        foreach (array_keys(self::TAGS) as $known) {
            if ($key === strtolower($known) || $key === substr(strtolower($known), 0, 2)) {
                return $known;
            }
        }

        return null;
    }

    /** The language picked on a Colorpack screen (link first, then cookie), or null. */
    public static function chosen(): ?string
    {
        try {
            $input = Factory::getApplication()->getInput();
            $tag   = self::normalize($input->get->getString(self::PARAM, ''));

            if ($tag !== null) {
                self::remember($tag);

                return $tag;
            }

            return self::normalize($input->cookie->getString(self::COOKIE, ''));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** The language the screen is shown in right now. */
    public static function active(): string
    {
        $tag = self::chosen();

        if ($tag !== null) {
            return $tag;
        }

        try {
            return self::normalize(Factory::getApplication()->getLanguage()->getTag()) ?? 'en-GB';
        } catch (\Throwable $e) {
            return 'en-GB';
        }
    }

    public static function remember(string $tag): void
    {
        try {
            Factory::getApplication()->getInput()->cookie->set(self::COOKIE, $tag, [
                'expires'  => time() + 31536000,
                'path'     => '/',
                'secure'   => Uri::getInstance()->isSsl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        } catch (\Throwable $e) {
            // The choice still applies to this request.
        }
    }

    /**
     * Load the chosen language over the current one for an extension.
     *
     * @param   string    $extension  e.g. com_x, plg_system_x, mod_x
     * @param   string[]  $paths      base folders relative to the site root ('' = site, 'administrator', 'plugins/system/x')
     */
    public static function apply(string $extension, array $paths = ['administrator']): void
    {
        $tag = self::chosen();

        if ($tag === null) {
            return;
        }

        try {
            $lang = Factory::getApplication()->getLanguage();

            foreach ($paths as $path) {
                $base = rtrim(JPATH_ROOT . '/' . trim((string) $path, '/'), '/');
                $lang->load($extension, $base, $tag, true, false);
            }
        } catch (\Throwable $e) {
            // Language is cosmetic: keep whatever is loaded.
        }
    }

    /** Apply the language and put the switch on the toolbar of a component screen. */
    public static function boot(string $component): void
    {
        self::apply($component, ['administrator', 'administrator/components/' . $component]);

        if (self::$toolbar) {
            return;
        }

        self::$toolbar = true;

        try {
            $doc     = Factory::getApplication()->getDocument();
            $toolbar = method_exists($doc, 'getToolbar') ? $doc->getToolbar('toolbar') : Toolbar::getInstance('toolbar');
            $html    = self::switchHtml();

            try {
                $toolbar->customButton('colorpack-lang')->html($html);
            } catch (\Throwable $e) {
                $toolbar->appendButton('Custom', $html, 'colorpack-lang');
            }
        } catch (\Throwable $e) {
            // No toolbar on this page.
        }
    }

    /** The switch: two links, Thai first, each in its own language. */
    public static function switchHtml(): string
    {
        $active = self::active();
        $html   = '';

        if (!self::$styled) {
            self::$styled = true;
            $html .= '<style>.cp-lang{display:inline-flex;align-items:center;gap:2px;padding:2px;border-radius:999px;'
                . 'background:var(--bs-secondary-bg,rgba(0,0,0,.06));vertical-align:middle;margin-inline:.25rem}'
                . '.cp-lang__icon{display:inline-flex;padding:0 .35rem 0 .45rem;opacity:.7}'
                . '.cp-lang__btn{display:inline-flex;align-items:center;min-height:32px;padding:0 .8rem;border-radius:999px;'
                . 'font-size:.875rem;font-weight:600;line-height:1;color:inherit;text-decoration:none}'
                . '.cp-lang__btn:hover{background:rgba(0,0,0,.06);color:inherit}'
                . '.cp-lang__btn[aria-current="true"]{background:var(--bs-primary,#2a69b8);color:#fff}'
                . '.cp-lang__btn:focus-visible{outline:3px solid var(--bs-primary,#2a69b8);outline-offset:2px}</style>';
        }

        $html .= '<div class="cp-lang" role="group" aria-label="ภาษา / Language">'
            . '<span class="cp-lang__icon" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" '
            . 'stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20'
            . 'M12 2a15 15 0 0 0 0 20"/></svg></span>';

        foreach (self::TAGS as $tag => [$short, $name, $code]) {
            $uri = clone Uri::getInstance();
            $uri->setVar(self::PARAM, $tag);
            $html .= '<a class="cp-lang__btn" lang="' . $code . '" title="' . $name . '" href="'
                . htmlspecialchars($uri->toString(['path', 'query', 'fragment']), ENT_QUOTES, 'UTF-8') . '"'
                . ($tag === $active ? ' aria-current="true"' : '') . '>' . $short . '</a>';
        }

        return $html . '</div>';
    }
}
