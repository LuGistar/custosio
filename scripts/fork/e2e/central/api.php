<?php
/*
 * api.php METHOD PATH [PHP-EXPRESSION] ; a JSON request body is read from stdin when E2E_BODY=1.
 * Calls the central server's REST API with the token file. Without an expression prints "status body"; with one,
 * prints its value ($s = HTTP status, $r = decoded body, $d = $r['data']) as JSON scalar or string.
 */
PHP_SAPI === 'cli' || exit(1);
[, $method, $path] = $argv;
$token = trim(file_get_contents('/e2e-secrets/api-token'));
$ch    = curl_init('http://127.0.0.1:8080/index.php/api/' . $path);
$head  = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
$opts  = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 180];

if (getenv('E2E_BODY'))
{
	$head[]                   = 'Content-Type: application/json';
	$opts[CURLOPT_POSTFIELDS] = stream_get_contents(STDIN);
}

curl_setopt_array($ch, $opts + [CURLOPT_HTTPHEADER => $head]);
$raw = (string) curl_exec($ch);
$s   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
// Everything the API returns except a site record (which legitimately shows its key to an administrator) is scanned
// for leaked secrets later.
if ($s >= 400)
{
	file_put_contents('/e2e-out/api-errors.log', "$method $path $s $raw\n", FILE_APPEND);
}

$r = json_decode($raw, true);

if (!isset($argv[3]))
{
	echo $s, ' ', $raw, PHP_EOL;
	exit(0);
}

$d     = $r['data'] ?? null;
$value = eval('return ' . $argv[3] . ';');
echo is_string($value) ? $value : json_encode($value), PHP_EOL;
