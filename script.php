<?php
/*
 * @package    plg_system_adminpath
 * @version    1.2.0
 * @since      1.0.0
 * @author     Ilya A.Zhulin <ilya.zhulin@hotmail.com>
 * @copyright  ©Ilya A.Zhulin, 2026
 * @license    GNU General Public License version 2 or later;
 *
 * The last change: 09.12.2026, 23:44
 */

defined('_JEXEC') or die;

/**
 * Plg_system_adminpath script file.
 *
 * @package   plg_system_adminpath
 * @since     1.0.0
 */

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\ParameterType;

class PlgSystemAdminPathInstallerScript
{
	/**
	 * Constructor
	 *
	 * @param   JAdapterInstance  $adapter  The object responsible for running this script
	 *
	 * @since   1.0.0
	 */
	public function __construct(InstallerAdapter $adapter) {}

	/**
	 * Called before any type of action
	 *
	 * @param   string            $route    Which action is happening (install|uninstall|discover_install|update)
	 * @param   JAdapterInstance  $adapter  The object responsible for running this script
	 *
	 * @return  boolean  True on success
	 *
	 * @since   1.0.0
	 */
	public function preflight($route, InstallerAdapter $adapter)
	{
		// Проверка версии Joomla
		if (version_compare(JVERSION, '5.0', '<'))
		{
			throw new RuntimeException('This plugin requires Joomla 5.0 or later.');
		}

		// Проверка PHP версии
		if (version_compare(PHP_VERSION, '8.1', '<'))
		{
			throw new RuntimeException('This plugin requires PHP 8.1 or later.');
		}
	}

	/**
	 * Called after any type of action
	 *
	 * @param   string            $route    Which action is happening (install|uninstall|discover_install|update)
	 * @param   JAdapterInstance  $adapter  The object responsible for running this script
	 *
	 * @return  boolean  True on success
	 *
	 * @since   1.1.0  (реализация с напоминанием об IP)
	 */
	public function postflight($route, InstallerAdapter $adapter)
	{
		if ($route !== 'install' && $route !== 'update')
		{
			return;
		}

		$app      = Factory::getApplication();
		$clientIp = (string) $app->getInput()->server->get('REMOTE_ADDR', '');

		// Языковой файл плагина может лежать и в site-, и в administrator-каталоге,
		// в зависимости от того, установлен пакет или разложены файлы вручную.
		$language = Factory::getLanguage();
		$language->load('plg_system_adminpath', JPATH_ADMINISTRATOR, null, true, true);
		$language->load('plg_system_adminpath', JPATH_SITE, null, true, true);

		$pluginId = 0;
		$params   = [];

		try
		{
			$record   = \Joomla\CMS\Extension\ExtensionHelper::getExtensionRecord('adminpath', 'plugin', null, 'system');
			$pluginId = $record ? (int) $record->extension_id : 0;
			$params   = $record && !empty($record->params) ? (json_decode($record->params, true) ?: []) : [];
		}
		catch (\Throwable $e)
		{
			$pluginId = 0;
			$params   = [];
		}

		// Первая установка: случайный секрет, IP установщика в белом списке,
		// блокировка прямого доступа включена. При обновлении ничего не меняем.
		if ($route === 'install')
		{
			$changed = false;

			if (trim((string) ($params['secret_path'] ?? '')) === '')
			{
				$params['secret_path'] = $this->generateSecret();
				$changed               = true;
			}

			$ips = $this->splitIps((string) ($params['allowed_ips'] ?? ''));

			if ($clientIp !== '' && !in_array($clientIp, $ips, true))
			{
				$ips[]  = $clientIp;
				$changed = true;
			}

			$params['allowed_ips'] = implode("\n", $ips);

			if (!isset($params['block_direct']))
			{
				$params['block_direct'] = '1';
				$changed                = true;
			}

			if ($changed && $pluginId > 0)
			{
				$this->saveParams($pluginId, $params);
			}
		}

		$settingsUrl = 'index.php?option=com_plugins&task=plugin.edit';

		if ($pluginId > 0)
		{
			$settingsUrl .= '&extension_id=' . $pluginId;
		}

		$secret = trim((string) ($params['secret_path'] ?? ''));

		if ($secret !== '')
		{
			$adminUrl     = Uri::root() . 'administrator?' . $secret;
			$adminUrlHtml = htmlspecialchars($adminUrl, ENT_QUOTES, 'UTF-8');

			$message = Text::sprintf('PLG_SYSTEM_ADMINPATH_INSTALL_MESSAGE', $adminUrlHtml, $settingsUrl);

			// Языковой файл может быть недоступен в контексте установщика:
			// показываем текст без перевода, но не сырой ключ.
			if (strpos($message, 'PLG_SYSTEM_ADMINPATH_INSTALL_MESSAGE') !== false)
			{
				$message = '<strong>Admin Path:</strong> ваш адрес админки: <a href="' . $adminUrlHtml . '">' . $adminUrlHtml
					. '</a><br>Сохраните эту ссылку: без неё вход только с IP из белого списка.<br>'
					. '<a href="' . $settingsUrl . '">Настройки плагина</a>';
			}

			$app->enqueueMessage($message, 'notice');

			return;
		}

		$message = Text::sprintf('PLG_SYSTEM_ADMINPATH_SETTINGS_MESSAGE', $settingsUrl);

		if (strpos($message, 'PLG_SYSTEM_ADMINPATH_SETTINGS_MESSAGE') !== false)
		{
			$message = '<strong>Admin Path:</strong> секретный параметр не задан, блокировка прямого доступа выключена. '
				. '<a href="' . $settingsUrl . '">Открыть настройки плагина</a>.';
		}

		$app->enqueueMessage($message, 'warning');
	}

	/**
	 * Генерирует секретный параметр: только [a-z0-9], проходит фильтр cmd.
	 *
	 * @return  string
	 *
	 * @since   1.2.0
	 */
	private function generateSecret(): string
	{
		try
		{
			return bin2hex(random_bytes(6));
		}
		catch (\Throwable $e)
		{
			return substr(md5(uniqid('', true)), 0, 12);
		}
	}

	/**
	 * Разбирает список IP из строки.
	 *
	 * @param   string  $value  Значение поля
	 *
	 * @return  array
	 *
	 * @since   1.2.0
	 */
	private function splitIps(string $value): array
	{
		if (trim($value) === '')
		{
			return [];
		}

		return array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $value))));
	}

	/**
	 * Сохраняет параметры плагина.
	 *
	 * @param   integer  $pluginId  ID расширения
	 * @param   array    $params    Параметры
	 *
	 * @return  void
	 *
	 * @since   1.2.0
	 */
	private function saveParams(int $pluginId, array $params): void
	{
		try
		{
			$db    = Factory::getContainer()->get('DatabaseDriver');
			$query = $db->getQuery(true)
				->update($db->quoteName('#__extensions'))
				->set($db->quoteName('params') . ' = :params')
				->where($db->quoteName('extension_id') . ' = :id')
				->bind(':params', json_encode($params))
				->bind(':id', $pluginId, ParameterType::INTEGER);

			$db->setQuery($query)->execute();
		}
		catch (\Throwable $e)
		{
			Factory::getApplication()->enqueueMessage(
				'Notice: could not save plugin parameters. Please check them manually.',
				'warning'
			);
		}
	}

	/**
	 * Called on installation
	 *
	 * @param   JAdapterInstance  $adapter  The object responsible for running this script
	 *
	 * @return  boolean  True on success
	 *
	 * @since   1.0.0
	 */
	public function install(InstallerAdapter $adapter)
	{
		$this->enablePlugin('system', 'adminpath');
	}

	/**
	 * Включает плагин после установки или обновления.
	 *
	 * @param   string  $folder   Группа плагина
	 * @param   string  $element  Элемент плагина
	 *
	 * @return  void
	 *
	 * @since   1.0.0
	 */
	private function enablePlugin($folder, $element)
	{
		try
		{
			$db = Factory::getContainer()->get('DatabaseDriver');

			$query = $db->getQuery(true)
				->update($db->quoteName('#__extensions'))
				->set($db->quoteName('enabled') . ' = 1')
				->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
				->where($db->quoteName('folder') . ' = ' . $db->quote($folder))
				->where($db->quoteName('element') . ' = ' . $db->quote($element));

			$db->setQuery($query);
			$db->execute();
			Factory::getApplication()->enqueueMessage(
				'Plugin enabled.',
				'info'
			);

		}
		catch (Exception $e)
		{
			// Логируем ошибку, но не прерываем установку
			Factory::getApplication()->enqueueMessage(
				'Notice: Could not auto-enable plugin. Please enable it manually in Plugin Manager.',
				'warning'
			);
		}
	}

	/**
	 * Called on update
	 *
	 * @param   JAdapterInstance  $adapter  The object responsible for running this script
	 *
	 * @return  boolean  True on success
	 *
	 * @since   1.0.0
	 */
	public function update(InstallerAdapter $adapter)
	{
		$this->enablePlugin('system', 'adminpath');
	}

	/**
	 * Called on uninstallation
	 *
	 * @param   JAdapterInstance  $adapter  The object responsible for running this script
	 *
	 * @since   1.0.0
	 */
	public function uninstall(InstallerAdapter $adapter) {}
}
