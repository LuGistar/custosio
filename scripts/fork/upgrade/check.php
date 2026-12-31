<?php
/**
 * Functional checks over HTTP, the way a user and an API client reach the installation. Prints PASS/FAIL lines.
 *
 *   php check.php login <facts.json>                        logins, MFA, permissions, API
 *   php check.php websave <facts.json> <value>              save the "none" site's form with config[pnpt.note]=value
 *   php check.php session-save <facts.json>                 log in and keep the session cookie in <facts.json>.jar
 *   php check.php session-alive <facts.json>                the saved cookies reach that session
 *   php check.php session-ended <facts.json>                the kept session is refused
 */
[, $mode, $factsFile] = $argv;
$facts = json_decode(file_get_contents($factsFile), true);
require '/var/www/html/vendor/autoload.php';

const BASE = 'http://localhost/';
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
	global $failed;
	$failed += $ok ? 0 : 1;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : " [$detail]") . "\n";
}

function http(string $url, ?CurlHandle $session = null, ?array $post = null, array $headers = []): array
{
	$ch = $session ?? curl_init();
	curl_setopt_array($ch, [
		CURLOPT_URL            => str_starts_with($url, 'http') ? $url : BASE . ltrim($url, '/'),
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_HTTPHEADER     => $headers,
		CURLOPT_TIMEOUT        => 60,
		CURLOPT_COOKIEFILE     => '',
	]);
	$post === null
		? curl_setopt($ch, CURLOPT_HTTPGET, true)
		: curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
	$body = (string) curl_exec($ch);

	return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body, curl_getinfo($ch, CURLINFO_EFFECTIVE_URL), $ch];
}

/** The fields a browser would submit for the form containing the given field. */
function formFields(string $html, string $contains): array
{
	$dom = new DOMDocument();
	@$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
	$xp   = new DOMXPath($dom);
	$form = $xp->query(sprintf('//form[.//*[@name="%s"]]', $contains))->item(0);

	if (!$form)
	{
		return [null, ''];
	}

	$pairs = [];

	foreach ($xp->query('.//input[@name]|.//select[@name]|.//textarea[@name]', $form) as $el)
	{
		$type = strtolower($el->getAttribute('type'));

		if (in_array($type, ['submit', 'button', 'file']) || (in_array($type, ['checkbox', 'radio']) && !$el->hasAttribute('checked')))
		{
			continue;
		}

		if ($el->nodeName === 'select')
		{
			$options = $xp->query('.//option[@selected]', $el);

			if (!$options->length && !$el->hasAttribute('multiple'))
			{
				$options = $xp->query('.//option', $el);
			}

			foreach ($options as $option)
			{
				$pairs[] = [$el->getAttribute('name'), $option->getAttribute('value')];

				if (!$el->hasAttribute('multiple'))
				{
					break;
				}
			}

			continue;
		}

		$pairs[] = [$el->getAttribute('name'), $el->nodeName === 'textarea' ? $el->textContent : ($el->hasAttribute('value') ? $el->getAttribute('value') : 'on')];
	}

	parse_str(implode('&', array_map(fn($p) => rawurlencode($p[0]) . '=' . rawurlencode($p[1]), $pairs)), $fields);

	return [$fields, $form->getAttribute('action')];
}

/** Returns the logged in session, or null. */
function login(string $user, string $password): ?CurlHandle
{
	[, $html, , $ch] = http('index.php?view=login');
	[$fields] = formFields($html, 'password');

	if ($fields === null)
	{
		return null;
	}

	[, $body, $url] = http('index.php?view=login&task=login', $ch, ['username' => $user, 'password' => $password] + $fields);

	// Still on a page with the password field: refused
	return str_contains($body, 'id="password"') ? null : $ch;
}

function mfa(CurlHandle $ch, string $code): bool
{
	[, $html] = http('index.php?view=captive', $ch);
	[$fields, $action] = formFields($html, 'code');

	if ($fields === null)
	{
		return false;
	}

	$action = html_entity_decode($action);
	http($action, $ch, ['code' => $code] + $fields);
	[, , $url] = http('index.php?view=sites', $ch);

	return !str_contains($url, 'captive') && !str_contains($url, 'login');
}

$passwords = $facts['passwords'];

if (in_array($mode, ['session-save', 'session-alive', 'session-ended'], true))
{
	$jar = $factsFile . '.jar';

	if ($mode === 'session-save')
	{
		@unlink($jar);
		$ch = login('admin', $passwords['admin']);
		check('session: login', $ch !== null);
		curl_setopt($ch, CURLOPT_COOKIEJAR, $jar);
		curl_setopt($ch, CURLOPT_COOKIELIST, 'FLUSH');
	}
	else
	{
		check('session: the cookie file exists', is_file($jar) && filesize($jar) > 0);
		$ch = curl_init();
		curl_setopt($ch, CURLOPT_COOKIEFILE, $jar);
	}

	[$code, $body, $url] = http('index.php?view=main', $ch);
	$loginForm = str_contains($body, 'id="password"');
	// "ended" needs the login form: an error page or no answer proves nothing
	check("session: $mode", $mode === 'session-ended' ? $loginForm : $code === 200 && !$loginForm, "HTTP $code $url");
	exit($failed ? 1 : 0);
}

if ($mode === 'websave')
{
	$ch = login('admin', $passwords['admin']);
	check('websave: super user login', $ch !== null);
	$id = $facts['sites']['none']['id'];
	[$code, $html] = http("index.php?view=site&task=edit&id=$id", $ch);
	[$fields, $action] = formFields($html, 'apiToken');
	check('websave: site form loads', $fields !== null, "HTTP $code");
	$fields['task'] = 'save';
	$fields['id']   = $id;
	$fields['config']['pnpt.note'] = $argv[3];
	[$code, $body, $url] = http("index.php?view=site&task=save&id=$id", $ch, $fields);
	check('websave: form accepted', $code === 200 && !str_contains($url, 'task=edit'), "HTTP $code $url");
	exit($failed ? 1 : 0);
}

foreach (['admin', 'weak', 'strong'] as $user)
{
	check("login: $user with the password set before the upgrade", login($user, $passwords[$user]) !== null);
}

check('login: wrong password is refused', login('strong', $passwords['strong'] . 'x') === null);

$totp = \OTPHP\TOTP::createFromSecret($facts['totp']);
$ch   = login('mfa', $passwords['mfa']);
check('mfa: password accepted', $ch !== null);

if ($ch)
{
	[, , $url] = http('index.php?view=sites', $ch);
	check('mfa: second factor is demanded', str_contains($url, 'captive'), $url);
	check('mfa: wrong code is refused', !mfa($ch, $totp->now() === '000000' ? '111111' : '000000'));
	check('mfa: right code is accepted', mfa($ch, $totp->now()));
}

// Permissions: "weak" is a Viewer of the site "none" only, "strong" a Manager of the other three
foreach (['weak' => [['none'], ['empty', 'redirect', 'connected']], 'strong' => [['empty', 'redirect', 'connected'], ['none']]] as $user => [$allowed, $denied])
{
	$ch = login($user, $passwords[$user]);

	if (!$ch)
	{
		check("acl: $user login", false);
		continue;
	}

	// The dashboard is the site list available to both viewers and managers.
	[$listCode, $list] = http('index.php?view=main', $ch);
	check("acl: $user site list loads", $listCode === 200, "HTTP $listCode");
	$dom = new DOMDocument();
	@$dom->loadHTML('<?xml encoding="utf-8"?>' . $list);
	$listText = $dom->textContent;

	foreach ($allowed as $key)
	{
		[$code] = http('index.php?view=site&task=read&id=' . $facts['sites'][$key]['id'], $ch);
		check("acl: $user sees site $key", str_contains($listText, $facts['sites'][$key]['name']));
		check("acl: $user may open site $key", $code === 200, "HTTP $code");
	}

	foreach ($denied as $key)
	{
		[$code] = http('index.php?view=site&task=read&id=' . $facts['sites'][$key]['id'], $ch);
		check("acl: $user does not see site $key", !str_contains($listText, $facts['sites'][$key]['name']));
		// 2.6.0 answers a refused page with 500, the fork with 403
		check("acl: $user may not open site $key", $code === 403 || $code === 404 || (($argv[3] ?? '') === 'old' && $code === 500), "HTTP $code");
	}
}

$api = function (string $token): array {
	[$code, $body] = http('index.php/api/v1/sites', null, null, ["Authorization: Bearer $token"]);
	$ids = array_map(fn($s) => (int) ($s['id'] ?? 0), json_decode($body, true)['data'] ?? []);
	sort($ids);

	return [$code, $ids, $body];
};
$ids = fn(string ...$keys) => array_values(array_map(fn($k) => $facts['sites'][$k]['id'], $keys));

[$code, $got, $body] = $api($facts['tokens']['admin']);
check('api: super user token lists all sites', $code === 200 && $got === $ids('none', 'empty', 'explicit', 'redirect', 'connected'), "HTTP $code " . substr($body, 0, 200));
[$code, $got] = $api($facts['tokens']['weak']);
check('api: viewer token lists only its site', $code === 200 && $got === $ids('none'), "HTTP $code " . implode(',', $got));
[$code] = $api('invalid-token');
check('api: invalid token refused', $code === 401 || $code === 403, "HTTP $code");

exit($failed ? 1 : 0);
