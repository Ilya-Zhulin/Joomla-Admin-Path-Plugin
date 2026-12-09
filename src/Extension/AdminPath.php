<?php
/*
 * @package    plg_system_adminpath
 * @version    1.0.0
 * @author     Ilya A.Zhulin <ilya.zhulin@hotmail.com>
 * @copyright  ©Ilya A.Zhulin, 2026
 * @license    GNU General Public License version 2 or later;
 *
 * The last change: 12.02.2026, 16:06
 */

namespace Joomla\Plugin\System\AdminPath\Extension;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;

defined('_JEXEC') or die;

class AdminPath extends CMSPlugin implements SubscriberInterface
{
	/**
	 * Load the language file on instantiation
	 *
	 * @var    boolean
	 * @since  1.0.0
	 */
	protected $autoloadLanguage = true;

	/**
	 * Returns an array of events this subscriber will listen to.
	 *
	 * @return  array
	 *
	 * @since   1.0.0
	 */
	public static function getSubscribedEvents(): array
	{
		return [
			'onAfterInitialise'    => 'onAfterInitialise',
			'onContentPrepareForm' => 'onContentPrepareForm',
			'onAjaxAdminpath'      => 'onAjaxAdminpath',
			'onBeforeCompileHead'  => 'onBeforeCompileHead',
		];
	}

	/**
	 * AJAX handler for session status check
	 *
	 * @param   EventInterface  $event  The event object
	 *
	 * @return  void
	 *
	 * @since   1.0.0
	 */
	public function onAjaxAdminpath()
	{
		$app = Factory::getApplication();

		if (!$app->isClient('administrator'))
		{
			echo new JsonResponse('', 'Client is not administrator', true);
			$app->close();
		}

		$session = $app->getSession();
		$allowed = $session->get('adminpath_allowed', 0);

		echo new JsonResponse((bool) $allowed, '', false);

		$app->close();
	}

	/**
	 * Before compile head event - load language strings for JavaScript
	 *
	 * @param   EventInterface  $event  The event object
	 *
	 * @return  void
	 *
	 * @since   1.0.0
	 */
	public function onBeforeCompileHead(EventInterface $event = null)
	{
		$app = Factory::getApplication();

		if (!$app->isClient('administrator'))
		{
			return;
		}

		$input = $app->getInput();

		// Загружаем языковые строки только на странице настроек плагина
		if ($input->get('option') === 'com_plugins' &&
			$input->get('view') === 'plugin')
		{
			// Получаем текущий плагин из базы
			$pluginId = (int) $input->get('extension_id');
			$db       = Factory::getContainer()->get('DatabaseDriver');
			$query    = $db->getQuery(true)
				->select($db->quoteName('element'))
				->from($db->quoteName('#__extensions'))
				->where($db->quoteName('extension_id') . ' = :id')
				->bind(':id', $pluginId);
			$db->setQuery($query);
			$element = $db->loadResult();
			// Если это наш плагин
			if ($element === 'adminpath')
			{
				Text::script('PLG_SYSTEM_ADMINPATH_YOUR_ADMIN_URL');
				Text::script('PLG_SYSTEM_ADMINPATH_COPY_LINK');
				Text::script('PLG_SYSTEM_ADMINPATH_OPEN_LINK');
				Text::script('PLG_SYSTEM_ADMINPATH_COPIED');
				Text::script('PLG_SYSTEM_ADMINPATH_WARNING_BLOCK');
			}
		}
	}

	/**
	 * After initialise event - handle admin access with secret parameter
	 *
	 * @param   EventInterface  $event  The event object
	 *
	 * @return  void
	 *
	 * @since   1.0.0
	 */
	public function onAfterInitialise(EventInterface $event = null)
	{
		$app = Factory::getApplication();

		// Работаем только в админке
		if (!$app->isClient('administrator'))
		{
			return;
		}
		
		$secretParam  = trim((string) $this->params->get('secret_path', ''));
		$blockDirect  = (bool) $this->params->get('block_direct', 0);
		$redirectType = $this->params->get('redirect_type', '404');
		$customUrl    = $this->params->get('custom_redirect_url', '');
		$allowedIps   = (string) $this->params->get('allowed_ips', '');
		$ipPrompt     = (bool) $this->params->get('ip_prompt', 0);

		$input       = $app->getInput();
		$session     = $app->getSession();
		$uri         = Uri::getInstance();

		// Запоминаем IP из ссылки напоминания: Joomla может перенаправить
		// на страницу настроек без этого параметра в URL.
		$addIp = trim((string) $input->getString('add_ip', ''));

		if ($addIp !== '')
		{
			$session->set('adminpath_add_ip', $addIp);
		}

		// IP клиента. REMOTE_ADDR надёжнее заголовков (их можно подделать).
		// При работе за прокси/Cloudflare замените на доверенный заголовок.
		$clientIp = (string) $input->server->get('REMOTE_ADDR', '');

		// Разбор белого списка IP
		$ipList = [];
		if ($allowedIps !== '')
		{
			$ipList = array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $allowedIps))));
		}

		// Получаем все параметры запроса
		$allParams = $input->getArray();

		// Проверяем наличие секретного параметра
		$hasSecretParam = $secretParam !== '' && isset($allParams[$secretParam]);

		// Был ли доступ в сессии до этого запроса (нужно для определения "входа")
		$hadSessionAccess = (bool) $session->get('adminpath_allowed', 0);

		// Получаем флаг из сессии
		$allowed = $session->get('adminpath_allowed', 0);

		// IP из белого списка - доступ как обычно, без секрета
		$ipAllowed = $clientIp !== '' && in_array($clientIp, $ipList, true);

		if ($ipAllowed)
		{
			$session->set('adminpath_allowed', 1);
			$allowed = 1;
		}

		// Кука, установленная при предыдущем входе (до этого запроса)
		$hadPromptCookie = isset($_COOKIE['adminpath_prompted']);

		// Если есть секретный параметр - разрешаем доступ
		if ($hasSecretParam)
		{
			// Повторный вход (кука уже была) - отложим напоминание до авторизации
			if ($ipPrompt && !$ipAllowed && $hadPromptCookie)
			{
				setcookie('adminpath_show_prompt', '1', 0, '/');
			}

			$session->set('adminpath_allowed', 1);

			// Отмечаем в куки, что пользователь уже входил (session cookie)
			setcookie('adminpath_prompted', '1', 0, '/');

			// Удаляем секретный параметр из URL (чистый редирект)
			$cleanUri = clone $uri;
			$cleanUri->delVar($secretParam);

			$app->redirect($cleanUri->toString());
		}

		// Если прямой доступ заблокирован
		if ($blockDirect && !$allowed && $secretParam !== '')
		{
			$root = Uri::root();

			switch ($redirectType)
			{
				case 'home':
					$redirectUrl = $root;
					break;
				case 'custom':
					$redirectUrl = $customUrl ?: $root;
					break;
				default:
					// Отдаём 404 сразу, без редиректа: цикла быть не может,
					// а бот не получает лишний сигнал о существовании админки.
					$this->renderNotFound($app);
					return;
			}

			// Редирект внутрь админки даст бесконечный цикл
			if ($this->isAdminUrl($redirectUrl))
			{
				$this->renderNotFound($app);
				return;
			}

			$app->redirect($redirectUrl);
		}

		// Прямой вход (без секрета) повторного пользователя - отложим напоминание
		$isDirectLogin = (!$hadSessionAccess) && $hadPromptCookie && !$hasSecretParam;

		if ($ipPrompt && !$ipAllowed && $isDirectLogin)
		{
			setcookie('adminpath_show_prompt', '1', 0, '/');
		}

		// Показываем отложенное напоминание только авторизованным пользователям
		// (не на странице логина, где пользователь - гость)
		$user = Factory::getUser();
		$isLogged = ($user && $user->id > 0);

		if ($ipPrompt && !$ipAllowed && $isLogged && isset($_COOKIE['adminpath_show_prompt']))
		{
			$message = Text::sprintf(
				'PLG_SYSTEM_ADMINPATH_IP_PROMPT_MESSAGE',
				$clientIp,
				$this->getSettingsUrl($clientIp)
			);

			$app->enqueueMessage($message, 'notice');

			// Удаляем куку, чтобы не показывать повторно
			setcookie('adminpath_show_prompt', '', time() - 3600, '/');
		}

		// Секрет не задан - блокировка не работает, предупреждаем администратора
		if ($blockDirect && $secretParam === '' && $isLogged
			&& !$session->get('adminpath_no_secret_warned', 0))
		{
			$session->set('adminpath_no_secret_warned', 1);

			$app->enqueueMessage(
				Text::sprintf('PLG_SYSTEM_ADMINPATH_NO_SECRET_WARNING', $this->getSettingsUrl()),
				'warning'
			);
		}
	}

	/**
	 * Возвращает ссылку на настройки плагина.
	 *
	 * @param   string  $clientIp  IP для автоподстановки в белый список
	 *
	 * @return  string
	 *
	 * @since   1.1.1
	 */
	private function getSettingsUrl(string $clientIp = ''): string
	{
		$pluginId = 0;

		try
		{
			$record   = \Joomla\CMS\Extension\ExtensionHelper::getExtensionRecord('adminpath', 'plugin', null, 'system');
			$pluginId = $record ? (int) $record->extension_id : 0;
		}
		catch (\Throwable $e)
		{
			$pluginId = 0;
		}

		$url = 'index.php?option=com_plugins&task=plugin.edit';

		if ($pluginId > 0)
		{
			$url .= '&extension_id=' . $pluginId;
		}

		if ($clientIp !== '')
		{
			$url .= '&add_ip=' . urlencode($clientIp);
		}

		return $url;
	}

	/**
	 * Content prepare form event - load JavaScript for admin URL display
	 *
	 * @param   EventInterface  $event  The event object
	 *
	 * @return  void
	 *
	 * @since   1.0.0
	 */
	public function onContentPrepareForm(EventInterface $event)
	{
		$app = Factory::getApplication();

		if (!$app->isClient('administrator'))
		{
			return;
		}

		$form = $event->getArgument('0');
		$data = $event->getArgument('1');

		// Загружаем скрипт только для формы нашего плагина
		if ($form && $form->getName() === 'com_plugins.plugin')
		{
			if (is_object($data) && isset($data->element) && $data->element === 'adminpath')
			{
				$wa = $app->getDocument()->getWebAssetManager();
				$wa->registerAndUseScript(
					'plg_system.adminpath.adminpath',
					'plg_system_adminpath/adminpath.min.js',
					[],
					['defer' => true],
					['core']
				);

				// Автоподстановка IP из ссылки напоминания.
				// Joomla может перенаправить без add_ip в URL, поэтому берём из сессии.
				$addIp = trim((string) $app->getSession()->get('adminpath_add_ip', ''));

				if ($addIp === '')
				{
					$addIp = trim((string) $app->getInput()->getString('add_ip', ''));
				}

				if ($addIp !== '')
				{
					$params = $this->normaliseParams($data->params ?? []);

					$current = (string) ($params['allowed_ips'] ?? $form->getValue('allowed_ips', 'params'));
					$ips     = array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $current))));

					if (!in_array($addIp, $ips, true))
					{
						$ips[]  = $addIp;
						$merged = implode("\n", $ips);

						// Меняем данные до bind, иначе значение перезапишется из БД.
						// Форма ожидает массив (PluginModel отдаёт Registry::toArray()),
						// строка JSON приводит к пустым полям и сбросу параметров при сохранении.
						$params['allowed_ips'] = $merged;
						$data->params          = $params;

						$form->setValue('allowed_ips', 'params', $merged);
					}

					$app->getSession()->set('adminpath_add_ip', '');
				}
			}
		}
	}

	/**
	 * Приводит параметры плагина к массиву.
	 *
	 * @param   mixed  $params  Массив, Registry или JSON-строка
	 *
	 * @return  array
	 *
	 * @since   1.1.1
	 */
	private function normaliseParams($params): array
	{
		if ($params instanceof \Joomla\Registry\Registry)
		{
			return $params->toArray();
		}

		if (is_array($params))
		{
			return $params;
		}

		return json_decode((string) $params, true) ?: [];
	}

	/**
	 * Отдаёт ответ 404 напрямую, не через обработчик ошибок Joomla.
	 *
	 * В режиме offline ядро Joomla (ExceptionHandler) превращает 404
	 * в редирект на index.php, что в админке даёт бесконечный цикл.
	 *
	 * @param   CMSApplicationInterface  $app  Приложение
	 *
	 * @return  void
	 *
	 * @since   1.1.1
	 */
	private function renderNotFound(CMSApplicationInterface $app): void
	{
		$body = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
			. '<title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>';

		$app->setHeader('Status', '404 Not Found', true);
		$app->setHeader('Content-Type', 'text/html; charset=utf-8', true);
		$app->setHeader('Content-Length', (string) \strlen($body), true);
		$app->sendHeaders();

		echo $body;

		$app->close();
	}

	/**
	 * Проверяет, ведёт ли URL внутрь клиента administrator.
	 * Нужно, чтобы редирект не создавал бесконечный цикл.
	 *
	 * @param   string  $url  Абсолютный или относительный URL
	 *
	 * @return  boolean
	 *
	 * @since   1.1.1
	 */
	private function isAdminUrl(string $url): bool
	{
		$url = trim($url);

		// Пустая цель означает текущую страницу — это цикл
		if ($url === '')
		{
			return true;
		}

		// Относительный путь Joomla разворачивает от базового URL приложения,
		// т.е. в админке "index.php" превращается в "/administrator/index.php".
		if (!preg_match('#^[a-z][a-z0-9+.\-]*://#i', $url) && $url[0] !== '/')
		{
			$url = rtrim(Uri::base(true), '/') . '/' . $url;
		}

		try
		{
			$target = Uri::getInstance($url);
		}
		catch (\Throwable $e)
		{
			return true;
		}

		$targetHost = strtolower($target->getHost());
		$siteHost   = strtolower(Uri::getInstance()->getHost());

		// Чужой сайт — цикла в админке быть не может
		if ($targetHost !== '' && $siteHost !== '' && $targetHost !== $siteHost)
		{
			return false;
		}

		$targetPath = '/' . ltrim($this->normalisePath($target->getPath()), '/');
		$adminPath  = '/' . trim(Uri::base(true), '/');

		return $targetPath === $adminPath
			|| strpos($targetPath . '/', $adminPath . '/') === 0;
	}

	/**
	 * Убирает из пути сегменты "." и "..".
	 *
	 * @param   string  $path  Путь URL
	 *
	 * @return  string
	 *
	 * @since   1.1.1
	 */
	private function normalisePath(string $path): string
	{
		$parts = [];

		foreach (explode('/', str_replace('\\', '/', $path)) as $part)
		{
			if ($part === '' || $part === '.')
			{
				continue;
			}

			if ($part === '..')
			{
				array_pop($parts);
				continue;
			}

			$parts[] = $part;
		}

		return implode('/', $parts);
	}
}
