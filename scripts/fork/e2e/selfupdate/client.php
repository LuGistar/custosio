<?php
/**
 * The administrator of the lab: signs in to the web interface like a browser, or calls the JSON API.
 *
 *   web-update                  signs in, opens the self-update page, follows the update button to the end
 *   web-login                   signs in; exit 0 if the dashboard is reached
 *   api PATH                    GET /index.php/api/PATH with the token in LAB_TOKEN, prints "STATUS BODY"
 *
 * Environment: LAB_PASSWORD, LAB_TOKEN, LAB_SUCCESS (the translated success message).
 */

declare(strict_types=1);

const BASE = 'http://app/';

$curl = curl_init();
curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 600]);

function request(string $url, ?array $post = null, array $headers = []): array
{
	global $curl;

	curl_setopt($curl, CURLOPT_URL, $url);
	curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
	$post === null
		? curl_setopt($curl, CURLOPT_HTTPGET, true)
		: curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));

	$body = curl_exec($curl);
	$body !== false || fail('HTTP: ' . curl_error($curl));

	return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body, (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL)];
}

function fail(string $message): never
{
	fwrite(STDERR, "client: $message\n");
	exit(1);
}

/** Follows redirects one by one, printing each step, and returns the last page */
function follow(array $response): array
{
	for ($hops = 0; $response[2] !== '' && $hops < 10; $hops++)
	{
		$url = preg_replace('#^https?://[^/]+/#', BASE, $response[2]);
		echo '  -> ', preg_replace('/&[0-9a-f]{16,}=1/', '', substr($url, strlen(BASE))), "\n";
		$response = request($url);
	}

	return $response;
}

function token(string $html): string
{
	preg_match('/name="token"\s+value="([^"]+)"/', $html, $m) || fail('no token on the page');

	return $m[1];
}

function signIn(): void
{
	[, $html] = follow(request(BASE . 'index.php?view=login'));
	[, $html] = follow(
		request(
			BASE . 'index.php?view=login&task=login',
			['username' => 'labadmin', 'password' => getenv('LAB_PASSWORD'), 'token' => token($html)]
		)
	);
	!str_contains($html, 'id="loginForm"') || fail('sign-in refused');
	echo "signed in\n";
}

switch ($argv[1] ?? '')
{
	case 'api':
		[$status, $body] = request(
			BASE . 'index.php/api/' . $argv[2], null, ['Authorization: Bearer ' . getenv('LAB_TOKEN')]
		);
		echo $status, ' ', $body, "\n";
		break;

	case 'web-login':
		signIn();
		break;

	case 'web-update':
		signIn();
		[$status, $html] = follow(request(BASE . 'index.php?view=selfupdate&force=1'));
		preg_match('/href="([^"]*task=update[^"]*)"/', $html, $m)
			|| fail("no update button (HTTP $status)");
		$link = html_entity_decode($m[1]);
		$link = preg_replace('#^(https?://[^/]+)?/#', '', $link);
		echo "update button found\n";
		[$status, $html] = follow(request(BASE . $link));

		if (str_contains($html, 'task=postinstall') && str_contains($html, 'name="token"'))
		{
			echo "the new code asks to confirm the last step\n";
			[$status, $html] = follow(request(BASE . 'index.php?view=selfupdate&task=postinstall', ['token' => token($html)]));
		}

		$success = getenv('LAB_SUCCESS');

		if (!str_contains($html, $success) && !str_contains($html, addslashes($success))
		    && !str_contains($html, htmlspecialchars($success, ENT_QUOTES)))
		{
			preg_match_all('/<div[^>]*(?:toast-body|alert)[^>]*>(.*?)<\/div>/s', $html, $messages);
			fail("no success message (HTTP $status): " . trim(strip_tags(implode(' | ', $messages[1]))));
		}

		echo "success message shown\n";
		break;

	default:
		fail('usage: client.php web-update|web-login|api PATH');
}
