<?php
/**
 * Lab stubs on the loopback interface.
 *   php -S 0.0.0.0:8081 stub.php   "sites": /joomla/api is a stand-in for a Joomla site with the Panopticon connector
 *                                  (it accepts exactly one token), /redir/… redirects to another origin; all requests
 *                                  are logged
 *   php stub.php smtp <file>       an SMTP sink which appends every message to the file
 */
function joomla(string $path): void
{
	header('Content-Type: application/vnd.api+json');

	if (($_SERVER['HTTP_X_JOOMLA_TOKEN'] ?? '') !== base64_encode('sha256:1:pnpt-connected-site-token'))
	{
		http_response_code(401);
		echo '{"errors":[{"title":"Forbidden"}]}';

		return;
	}

	file_put_contents('/srv/stub-http.log', "ACCEPTED $path\n", FILE_APPEND);
	// The reported version can be changed by the test, to see that new data arrives
	$version = trim((string) @file_get_contents('/srv/joomla-version')) ?: '5.2.0';

	if (str_contains($path, '/panopticon/core/update'))
	{
		echo json_encode(['data' => ['type' => 'coreupdate', 'id' => '0', 'attributes' => [
			'current' => $version, 'currentStability' => 'stable', 'latest' => $version, 'latestStability' => 'stable',
			'phpVersion' => '8.3.0', 'extensionAvailable' => true, 'updateSiteAvailable' => true, 'maxCacheHours' => 6,
			'minimumStability' => 'stable', 'lastUpdateTimestamp' => time(),
		]]]);

		return;
	}

	$connector = ['extension_id' => 10, 'name' => 'Panopticon Connector', 'type' => 'component', 'element' => 'com_panopticon',
		'folder' => '', 'client_id' => 1, 'enabled' => 1, 'status' => 1, 'version' => '1.2.2', 'new_version' => null];

	if (str_contains($path, '/extensions'))
	{
		echo json_encode(['data' => [['type' => 'extensions', 'id' => '10', 'attributes' => $connector]], 'meta' => ['total-pages' => 1]]);

		return;
	}

	http_response_code(404);
	echo '{"errors":[{"title":"Resource not found","code":404}]}';
}

if (PHP_SAPI === 'cli-server')
{
	$auth = isset($_SERVER['HTTP_AUTHORIZATION']) || isset($_SERVER['HTTP_X_JOOMLA_TOKEN']) ? 'with-token' : 'no-token';
	$path = $_SERVER['REQUEST_URI'];
	file_put_contents('/srv/stub-http.log', sprintf("%s %s %s %s\n", $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_METHOD'], $path, $auth), FILE_APPEND);

	if (str_starts_with($path, '/joomla/'))
	{
		joomla($path);
	}
	elseif (str_starts_with($path, '/redir'))
	{
		header('Location: http://127.0.0.2:8081/target' . substr($path, 6), true, 301);
	}
	else
	{
		http_response_code(404);
	}

	return true;
}

if ($argv[1] === 'endoflife')
{
	$context = stream_context_create(['ssl' => ['local_cert' => $argv[2]]]);
	$server  = stream_socket_server('tls://127.0.0.1:443', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context) ?: exit($error);

	while (true)
	{
		if (!($c = @stream_socket_accept($server, -1)))
		{
			continue;
		}

		$request = (string) fgets($c);

		while (!in_array(fgets($c), ["\r\n", false], true))
		{
		}

		$file = $argv[3] . '/' . basename(explode(' ', $request)[1] ?? '');
		$body = is_file($file) ? file_get_contents($file) : '[]';
		fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
		fclose($c);
	}
}

$server = stream_socket_server('tcp://127.0.0.1:2525', $errno, $error) ?: exit($error);

while (true)
{
	if (!($c = @stream_socket_accept($server, -1)))
	{
		continue;
	}

	fwrite($c, "220 sink\r\n");
	$data = false;

	while (($line = fgets($c)) !== false)
	{
		if ($data)
		{
			file_put_contents($argv[2], $line, FILE_APPEND);

			if ($line === ".\r\n")
			{
				$data = false;
				fwrite($c, "250 ok\r\n");
			}

			continue;
		}

		$verb = strtoupper(substr($line, 0, 4));
		$data = $verb === 'DATA';
		fwrite($c, $data ? "354 go\r\n" : ($verb === 'QUIT' ? "221 bye\r\n" : "250 ok\r\n"));

		if ($verb === 'QUIT')
		{
			break;
		}
	}

	fclose($c);
}
