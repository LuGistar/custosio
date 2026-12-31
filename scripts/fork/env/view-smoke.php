<?php
/**
 * Calls the default GET task of every web view as a guest, as a user without privileges and as a Super User, and lists
 * every HTTP 500. Run through run-view-smoke.sh; it needs the throw-away environment and a running web server.
 */

const BASE     = 'http://127.0.0.1:8080/';
const PASSWORD = 'Qw8!zk4#Vn2@pL7$rTx9';

/** API endpoints have their own authentication and tests. */
const SKIP = ['api', 'mcp'];

/** Pages which are not the default task of a view. */
/** Controllers for background requests only: they have no HTML page, so their default task fails. */
const NO_PAGE = ['passkeys', 'pushsubscriptions'];

const EXTRA = ['policies&task=tos', 'policies&task=privacy', 'policies&task=edit', 'users&task=register',
	'users&task=pwreset'];

function request(string $jar, string $path, ?array $post = null): array
{
	$curl = curl_init(BASE . $path);
	curl_setopt_array(
		$curl, [
			CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
			CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 30,
		]
	);

	if ($post !== null)
	{
		curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
	}

	$body   = (string) curl_exec($curl);
	$result = [curl_getinfo($curl, CURLINFO_HTTP_CODE), $body, curl_getinfo($curl, CURLINFO_EFFECTIVE_URL)];
	unset($curl);

	return $result;
}

function login(string $jar, string $username): bool
{
	[, $html] = request($jar, 'index.php?view=login');
	preg_match('/name="token" value="([^"]+)"/', $html, $match);
	[, $html] = request(
		$jar, 'index.php?view=login&task=login',
		['username' => $username, 'password' => PASSWORD, 'token' => $match[1] ?? '']
	);

	return !str_contains($html, 'name="password"');
}

$views = [];

foreach (glob(__DIR__ . '/../../../src/Controller/*.php') as $file)
{
	$views[] = strtolower(basename($file, '.php'));
}

$views    = array_merge(array_values(array_diff($views, SKIP)), EXTRA);
$failures = [];

foreach (['guest' => null, 'user' => 'smokeuser', 'super' => 'smokeadmin'] as $identity => $username)
{
	$jar = tempnam(sys_get_temp_dir(), 'jar');

	foreach ($views as $view)
	{
		// Logging out, declining and the like must not carry over to the next view.
		if ($username !== null && !login($jar, $username))
		{
			// Already logged in, or the login itself failed; the latter shows below.
			[, $html] = request($jar, 'index.php?view=main');

			if (str_contains($html, 'name="password"'))
			{
				fwrite(STDERR, "Cannot log in as $username" . PHP_EOL);
				exit(2);
			}
		}

		[$status, $body, $url] = request($jar, 'index.php?view=' . $view);
		$where = str_replace(BASE, '', $url);
		printf("%-6s %-28s %d %s\n", $identity, $view, $status, $where === 'index.php?view=' . $view ? '' : '-> ' . $where);

		if (($status >= 500 || $status === 0) && !in_array($view, NO_PAGE, true))
		{
			$text       = preg_replace(['#<(script|style|svg)\b.*?</\1>#s', '/\s+/'], ['', ' '], $body);
			$failures[] = "$identity view=$view HTTP $status: " . substr(trim(strip_tags($text)), 0, 160);
		}
	}
}

echo PHP_EOL . 'Views checked: ' . count($views) . ', server errors: ' . count($failures) . PHP_EOL;

foreach ($failures as $failure)
{
	echo 'FAIL ' . $failure . PHP_EOL;
}

exit($failures ? 1 : 0);
