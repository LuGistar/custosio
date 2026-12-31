<?php
/** Release builds require two offline roots. This gate also runs inside the unpacked ZIP without tests. */
declare(strict_types=1);

define('AKEEBA', 1);

use Akeeba\Panopticon\Library\SelfUpdate\Signature;
use Akeeba\Panopticon\Library\SelfUpdate\TrustAnchor;

$root = rtrim($argv[1] ?? '', '/');
require $root . '/src/Library/SelfUpdate/Signature.php';
require $root . '/src/Library/SelfUpdate/TrustAnchor.php';

const FIXTURE_KEYS = [
	'RWTzbXqjwffSUrGQQRS9Qm6UxU4FqUCgs6dsmWmiQPRdo/u71iUFbo0D',
	'RWRjx1v1mpjCaz+FMWcWjv7tuxCtop0ZUmKnDGnEtROW9e1PjTuGq/YW',
	'RWT1n33IRH0GItj61GzxJZa6F/hi2P39lGtK5hRIkEhmIZZ15QCNYC7C',
];

$anchor = new TrustAnchor();

if (!$anchor->isConfigured() || !isset($anchor->rootKeys) || count($anchor->rootKeys) !== 2)
{
	fwrite(STDERR, "FAIL release build: the update addresses or the two offline roots are placeholders or unusable.\n");
	exit(1);
}

foreach (FIXTURE_KEYS as $fixture)
{
	[$id, $bytes] = Signature::parsePublicKey($fixture);

	if (isset($anchor->rootKeys[$id]) || in_array($bytes, $anchor->rootKeys, true))
	{
		fwrite(STDERR, "FAIL release build: test key in the trust anchor.\n");
		exit(1);
	}
}

echo "ok trust anchor: {$anchor->url}, two offline roots\n";
