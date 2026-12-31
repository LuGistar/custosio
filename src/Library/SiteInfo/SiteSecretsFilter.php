<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SiteInfo;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\User\User;
use Awf\Registry\Registry;
use Psr\Http\Message\RequestInterface;

/**
 * Removes secrets from site information before showing it to someone without the `admin` privilege on the site.
 *
 * The site configuration holds connection credentials, Administrator passwords, secret keys and download keys. This
 * works with lists of what MAY be shown, not of what must be hidden: anything added to the site configuration in the
 * future stays private until it is deliberately listed here.
 *
 * @since  __DEPLOY_VERSION__
 */
final class SiteSecretsFilter
{
	/** Site configuration paths which are safe to show as they are. */
	private const CONFIG_PATHS = [
		'cmsType',
		'config.groups',
		'config.core_update.install',
		'config.core_update.when',
		'config.core_update.time',
		'config.extensions_update.when',
		'config.extensions_update.time',
		'config.backup.max_age',
		'config.ssl.warning',
		'config.domain.warning',
		'core.current.version',
		'core.current.stability',
		'core.latest.version',
		'core.latest.stability',
		'core.minimumStability',
		'core.canUpgrade',
		'core.extensionAvailable',
		'core.updateSiteAvailable',
		'core.overridesChanged',
		'core.lastAttempt',
		'core.lastUpdateTimestamp',
		'core.lastAutoUpdateVersion',
		'core.php',
		'core.serverInfo',
		'core.panopticon.version',
		'core.panopticon.api',
		'core.coreChecksums.lastCheck',
		'core.coreChecksums.lastFailure',
		'core.coreChecksums.lastStatus',
		'core.coreChecksums.modifiedCount',
		'core.coreChecksums.modifiedFiles',
		'extensions.hasUpdates',
		'extensions.lastAttempt',
		'akeebabackup.info.installed',
		'akeebabackup.info.version',
		'akeebabackup.info.api',
		'akeebabackup.latest.id',
		'akeebabackup.latest.description',
		'akeebabackup.latest.status',
		'akeebabackup.latest.meta',
		'akeebabackup.latest.origin',
		'akeebabackup.latest.type',
		'akeebabackup.latest.profile_id',
		'akeebabackup.latest.backupstart',
		'akeebabackup.latest.backupend',
		'akeebabackup.latest.total_size',
		'ssl',
		'whois',
	];

	/** Extension record fields which are safe to show as they are. */
	private const EXTENSION_FIELDS = [
		'extension_id', 'package_id', 'name', 'description', 'type', 'element', 'folder', 'client_id', 'enabled',
		'protected', 'locked', 'author', 'authorUrl', 'authorEmail', 'hasUpdateSites', 'naughtyUpdates',
		'client_translated', 'type_translated', 'folder_translated', 'type_s', 'folder_s', 'client_s',
	];

	/**
	 * Remove the username and password, if any, from a URL.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function url(?string $url): ?string
	{
		return $url === null ? null : preg_replace('#^([a-z][a-z0-9+.\-]*://)[^/?\#]*@#i', '$1', $url);
	}

	/**
	 * Remove usernames and passwords from free text about a site, wherever they appear in it: those of the site's URL,
	 * and anything which looks like an address with credentials, with or without a scheme.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function text(string $text, ?string $siteUrl): string
	{
		if (preg_match('#^\s*[a-z][a-z0-9+.\-]*://([^/?\#]*)@#i', (string) $siteUrl, $matches))
		{
			$userInfo = $matches[1];
			$password = explode(':', $userInfo, 2)[1] ?? '';
			$secrets  = [$userInfo . '@', rawurldecode($userInfo) . '@'];

			// A user name on its own may well be an ordinary word of the text; a password is removed wherever it is
			if ($password !== '')
			{
				array_push($secrets, $userInfo, rawurldecode($userInfo), $password, rawurldecode($password));
			}

			if ($userInfo !== '')
			{
				$text = str_replace($secrets, '', $text);
			}
		}

		return preg_replace(
			['#([a-z][a-z0-9+.\-]*://)[^/?\#\s]*@#i', '#[^\s/?\#@:()<>\[\]"\',;]*:[^\s/?\#]*@(?=[^\s@])#'],
			['$1', ''],
			$text
		);
	}

	/**
	 * Mask the credentials of a site in text which the site itself may have written: response bodies and headers, error
	 * messages. A server can repeat whatever we sent to it, in whichever encoding it likes.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function response(string $text, ?string $siteUrl, ?Registry $config): string
	{
		$secrets = [];
		$pairs   = [];

		if (preg_match('#^\s*[a-z][a-z0-9+.\-]*://([^/?\#]*)@#i', (string) $siteUrl, $matches))
		{
			[$user, $password] = explode(':', $matches[1], 2) + [1 => ''];

			// An address without a password carries a token in place of the user name
			if ($password === '')
			{
				array_push($secrets, $user, rawurldecode($user), base64_encode($user . ':'));
			}

			$pairs[]   = [$user, $password];
			$pairs[]   = [rawurldecode($user), rawurldecode($password)];
			$secrets[] = $password;
			$secrets[] = rawurldecode($password);
		}

		if ($config !== null)
		{
			foreach ([
				         'config.apiKey', 'config.password', 'config.diaxeiristis_sunthimatiko', 'akeebabackup.info.secret',
				         'akeebabackup.endpoint.secret', 'akeebabackup.endpoint.token',
			         ] as $path)
			{
				$secrets[] = $config->get($path);
			}

			foreach (['config.username' => 'config.password', 'config.diaxeiristis_onoma' => 'config.diaxeiristis_sunthimatiko'] as $userPath => $passwordPath)
			{
				$pairs[] = [$config->get($userPath), $config->get($passwordPath)];
			}

			foreach ((array) $config->get('extensions.list', []) as $extension)
			{
				$downloadKey = (array) (((array) $extension)['downloadkey'] ?? []);
				$secrets[]   = $downloadKey['value'] ?? null;
			}
		}

		foreach ($pairs as [$user, $password])
		{
			if (is_scalar($password) && (string) $password !== '')
			{
				$secrets[] = base64_encode((is_scalar($user) ? $user : '') . ':' . $password);
			}
		}

		$text = self::mask($text, $secrets);

		return (string) preg_replace(
			[
				// Credentials we do not know the plain form of, e.g. because the message was cut short
				'#\b(Basic|Bearer)([ \t]+)(?!(?-i:[A-Z]?[a-z]+)(?![A-Za-z0-9+/=]))[A-Za-z0-9+/=._~\\\\\-]{8,}#i',
				'#((?:X[-_]Joomla[-_]Token|X[-_]Panopticon[-_]Token|X[-_]Akeeba[-_]Auth)(?:&quot;|&\#0?34;|["\'\]])*+\s*+(?:=>|=&gt;|[:=])\s*+(?:&quot;|&\#0?34;|["\'\[])*+\s*+)(?!(?:Basic|Bearer|Digest)\b)[^"\'<&,\s\]\*]{6,}#i',
				'#("(?:secret|password)"\s*:\s*")(?:\\\\.|[^"\\\\])+#',
				'#([a-z][a-z0-9+.\-]*://)[^/?\#\s"\'<>]*@#i',
			],
			['$1$2***', '$1***', '$1***', '$1'],
			$text
		);
	}

	/**
	 * Masks every form in which one of the secrets is likely to be repeated.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function mask(string $text, array $secrets, int $minLength = 3): string
	{
		$replace = [];

		foreach ($secrets as $secret)
		{
			// Masking one or two characters would destroy the text without protecting anything
			if (!is_scalar($secret) || strlen((string) $secret) < $minLength)
			{
				continue;
			}

			$secret = (string) $secret;
			$lower  = fn(string $encoded): string => preg_replace_callback(
				'/%[0-9A-F]{2}/', fn(array $m) => strtolower($m[0]), $encoded
			);

			// JSON \uXXXX escapes and numeric HTML entities of everything which is not a letter or digit
			$escaped = fn(string $format): string => preg_replace_callback(
				'/[^A-Za-z0-9]/', fn(array $m) => sprintf($format, ord($m[0])), $secret
			);

			foreach ([
				         $escaped('\\u%04x'), $escaped('\\u%04X'), $escaped('&#%d;'), $escaped('&#x%x;'),
				         $escaped('&#x%X;'),
				         $secret, rtrim($secret, '='), rawurlencode($secret), urlencode($secret),
				         $lower(rawurlencode($secret)), htmlspecialchars($secret, ENT_QUOTES),
				         substr((string) json_encode($secret), 1, -1),
				         substr((string) json_encode($secret, JSON_UNESCAPED_SLASHES), 1, -1),
			         ] as $form)
			{
				if (strlen($form) >= 3)
				{
					$replace[$form] = '***';
				}
			}
		}

		// strtr() always takes the longest match first
		return $replace === [] ? $text : strtr($text, $replace);
	}

	/**
	 * Removes the string arguments of a stack trace, which are cut short and therefore cannot be masked reliably.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function trace(string $trace): string
	{
		return (string) preg_replace("#'(?:\\\\.|[^'\\\\\n])*(?:'|(?=\n))#", "'…'", $trace);
	}

	/**
	 * The credentials a request presents to the server it is sent to.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function requestSecrets(RequestInterface $request): array
	{
		$secrets = [];

		foreach (['X-Joomla-Token', 'X-Panopticon-Token', 'X-Akeeba-Auth'] as $header)
		{
			$secrets[] = $request->getHeaderLine($header);
		}

		if (preg_match('#^(Basic|Bearer)\s+(\S+)$#i', $request->getHeaderLine('Authorization'), $matches))
		{
			$secrets[] = $matches[2];

			if (strcasecmp($matches[1], 'Basic') === 0)
			{
				$pair      = (string) base64_decode($matches[2]);
				$secrets[] = $pair;
				$secrets[] = explode(':', $pair, 2)[1] ?? '';
			}
		}

		$userInfo = $request->getUri()->getUserInfo();

		if ($userInfo !== '')
		{
			[$user, $password] = explode(':', $userInfo, 2) + [1 => ''];

			$secrets[] = $password === '' ? $user : $password;
			$secrets[] = rawurldecode($password === '' ? $user : $password);
			$secrets[] = base64_encode(rawurldecode($user) . ':' . rawurldecode($password));
		}

		parse_str($request->getUri()->getQuery(), $query);
		$secrets[] = $query['_akeebaAuth'] ?? '';

		// The older backup API versions can send the secret in the body of a form
		if (str_starts_with($request->getHeaderLine('Content-Type'), 'application/x-www-form-urlencoded'))
		{
			parse_str((string) $request->getBody(), $form);
			$secrets[] = $form['_akeebaAuth'] ?? '';
		}

		return array_values(array_filter($secrets, fn($x) => is_string($x) && $x !== ''));
	}

	/**
	 * The configuration of a site for someone who may manage it. Only Super Users get the connector token, and the copy
	 * of it kept with the Akeeba Backup connection options.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function managerConfig(Registry $config, User $user): object
	{
		if ($user->isSuperUser())
		{
			return $config->toObject();
		}

		$data    = json_decode($config->toString('JSON'));
		$secrets = [$config->get('config.apiKey'), $config->get('akeebabackup.endpoint.token')];

		unset($data->config->apiKey, $data->akeebabackup->endpoint->token);

		// Texts stored before there was any masking may repeat it
		$mask = static function (mixed &$value) use (&$mask, $secrets): void {
			if (is_string($value))
			{
				$value = self::mask($value, $secrets);
			}
			elseif (is_array($value) || is_object($value))
			{
				foreach ($value as &$item)
				{
					$mask($item);
				}
			}
		};

		$mask($data);

		return $data;
	}

	/**
	 * Return the part of a site's configuration which is safe to show.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function config(Registry $config): object
	{
		$safe = new Registry();

		foreach (self::CONFIG_PATHS as $path)
		{
			$value = $config->get($path);

			if ($value !== null)
			{
				$safe->set($path, $value);
			}
		}

		$extensions = $config->get('extensions.list');

		if ($extensions !== null)
		{
			$safe->set('extensions.list', (object) self::extensions((array) $extensions));
		}

		return $safe->toObject();
	}

	/**
	 * Return a list of extension records without download keys, and anything which may contain them.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public static function extensions(array $extensions): array
	{
		return array_map(
			function ($extension): object {
				$extension = (array) $extension;
				$safe      = array_intersect_key($extension, array_flip(self::EXTENSION_FIELDS));

				if (isset($extension['version']))
				{
					$safe['version'] = is_scalar($extension['version'])
						? $extension['version']
						: (object) array_intersect_key((array) $extension['version'], ['current' => 1, 'new' => 1, 'security' => 1]);
				}

				if (isset($extension['downloadkey']))
				{
					$downloadKey         = (array) $extension['downloadkey'];
					$safe['downloadkey'] = (object) [
						'supported' => (bool) ($downloadKey['supported'] ?? false),
						'valid'     => (bool) ($downloadKey['valid'] ?? false),
					];
				}

				return (object) $safe;
			},
			$extensions
		);
	}
}
