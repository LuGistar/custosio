# Core file checksum source

Core file integrity checks compare the core files of a managed site with a list of reference checksums. The fork has
**no default source**. Until an operator provides one, no check is made: the sites are not contacted, nothing is
reported or emailed, and the interface shows "not configured". Modified files found by an earlier check stay reported.

## Configuration

Set the base URL in one of these ways:

- System Configuration, field "Checksums source base URL"
- `php cli/panopticon.php config:set checksums_base_url https://checksums.example.org`
- the `PANOPTICON_CHECKSUMS_BASE_URL` environment variable

It must be an `https` URL without user name, password, query or fragment. Any other value is treated as not
configured. The Panopticon server does not download the lists itself: **every managed site** downloads them, so the
host must be reachable from the sites and present a certificate they trust. Redirects must stay on `https`.

## Layout

For a base URL `https://checksums.example.org` the connector requests

```
https://checksums.example.org/joomla/<version>/sha256_squash.json.gz
```

where `<version>` is the exact version of the site, for example `5.4.12`. The WordPress connector uses `/wordpress/`
instead of `/joomla/`; its behaviour has not been verified in this fork.

## File format

A gzip compressed JSON object. Each key is a path relative to the site root, each value the SHA-256 (hexadecimal) of
the file after every run of whitespace (`[\n\r\t\s\v]+`) has been replaced by a single space.

```json
{"index.php": "0f3c...", "libraries/src/Version.php": "9a1b..."}
```

The Joomla connector of the fork rejects the whole list if

- it is larger than 4 MiB compressed or 16 MiB unpacked,
- it is empty or not a JSON object,
- a path is empty, longer than 1024 bytes, absolute, or contains `..`, a backslash or a NUL byte,
- a checksum is not 64 hexadecimal characters.

A listed file which is missing, unreadable or not a regular file is reported as modified. Symbolic links are followed, also
out of the site root.

## Creating a list

Build it from the official release package of the same version, taken from a source you trust. A list built from a
running site would only confirm whatever that site contains. Unpack the package into an empty directory, save the
script outside of it, and run `php -f make-checksums.php -- <directory> > sha256_squash.json.gz`.

```php
<?php
$root  = rtrim($argv[1], '/');
$list  = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

foreach ($files as $file)
{
	$path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));

	// Sites delete or rename these after setup, or let their content change
	if (preg_match('#^(installation/|images/|administrator/logs/)|^robots\.txt\.dist$#', $path))
	{
		continue;
	}

	$list[$path] = hash('sha256', preg_replace('#[\n\r\t\s\v]+#ms', ' ', file_get_contents($file->getPathname())));
}

echo gzencode(json_encode((object) $list), 9);
```

The script leaves out what differs on a normal site: the `installation` directory (deleted by the setup),
`robots.txt.dist` (renamed or removed), `images/` (the media library of the site) and `administrator/logs/`. Files which
your sites remove or change on purpose have to be left out too, or they are reported after every check.

## Connector compatibility

| Central application | Connector | Result |
|---|---|---|
| This fork, source configured | fork | The connector downloads from the source and applies the checks listed above. |
| This fork, source configured | upstream, Joomla 4/5/6 1.1.1 to 1.2.2, Joomla 3 1.1.3 or later, WordPress 1.2.1 or later | The connector downloads from the source, without the checks listed above. |
| This fork, source configured | older than those versions | The connector ignores the URL and asks its built-in source. |
| This fork, no source | any | No request. |
| Without a source, older central application | fork | The connector answers 412 and contacts nobody; the check is recorded as failed. |

Update the central application first and the connectors afterwards. A fork connector behind an older central
application without a configured source can only record failed checks.

Connectors older than the versions above cannot be told where to download from. Update them before you rely on your own
source, and until then expect them to contact the source built into them.
