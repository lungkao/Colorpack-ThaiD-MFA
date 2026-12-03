<?php
/**
 * @package     Colorpack ThaiD MFA
 * @copyright   (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Colorpack\Plugin\Multifactorauth\ColorpackThaid\Extension\ColorpackThaid;
use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            function (Container $container) {
                $dispatcher = $container->get(DispatcherInterface::class);
                $plugin = new ColorpackThaid(
                    $dispatcher,
                    (array) PluginHelper::getPlugin('multifactorauth', 'colorpack_thaid')
                );
                $plugin->setApplication(Factory::getApplication());

                return $plugin;
            }
        );
    }
};
