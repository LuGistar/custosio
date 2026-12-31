<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Security;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Awf\Utils\Ip;

/**
 * Matches host names and IP addresses against an operator-defined list of forbidden IP ranges.
 *
 * This implements the operator-declared destination policy which prevents a site definition URL from pointing into
 * network space the operator has declared off-limits, e.g. the internal network of a multi-tenant installation.
 *
 * By default only link-local addresses are forbidden. Private networks are not: self-hosted installations monitor
 * sites on them, and only the operator knows their own network topology. An empty range list disables the policy.
 *
 * Each range expression may be a single IP address (192.168.1.1), an inclusive range (192.168.1.1-192.168.1.255), an
 * IP with a netmask (192.168.1.1/255.255.255.0), or a CIDR block (192.168.1.1/24). Both IPv4 and IPv6 are supported.
 *
 * IPv4 ranges also apply to IPv4 addresses written as `::a.b.c.d`, `::ffff:a.b.c.d` or within `64:ff9b::/96`. They are
 * not derived from 6to4 (`2002::/16`), Teredo (`2001::/32`) or local-use NAT64 (`64:ff9b:1::/48`) addresses; list
 * those IPv6 ranges explicitly if your network routes them.
 *
 * @since  1.4.0
 */
class ForbiddenIpRanges
{
	/**
	 * The ranges which apply when the configuration does not mention any: link-local addresses.
	 *
	 * @since __DEPLOY_VERSION__
	 */
	public const DEFAULT_RANGES = ['169.254.0.0/16', 'fe80::/10'];

	/**
	 * How long, in seconds, the addresses of a host name are reused within this process.
	 *
	 * Direct connections are made to the checked addresses, so a changed address is picked up after this time.
	 */
	private const RESOLVER_TTL = 30;

	/**
	 * How long, in seconds, a host name without any address is not looked up again, to bound the time spent waiting
	 * for the DNS. Applies when saving and to proxied requests, where such a host is let through.
	 */
	private const RESOLVER_FAILURE_TTL = 300;

	/**
	 * The same for direct connections, where such a host cannot be connected to. Kept short so that a host which
	 * resolves again is not reported as unreachable for long.
	 */
	private const DIRECT_RESOLVER_FAILURE_TTL = 10;

	/**
	 * Recently resolved host names, as host => [lookup time, addresses].
	 *
	 * @var   array<string, array{int, array<string>}>
	 */
	private static array $resolved = [];

	/**
	 * Like $resolved, for the wider lookup used to check a host which is not connected to directly.
	 *
	 * @var  array<string, array{0: int, 1: array<string>}>
	 */
	private static array $checked = [];

	/**
	 * The forbidden IP range expressions.
	 *
	 * @var   array<string>
	 * @since 1.4.0
	 */
	private array $ranges;

	/**
	 * Constructor.
	 *
	 * @param   array<string>|string|null  $ranges  The forbidden IP range expressions.
	 *
	 * @since   1.4.0
	 */
	public function __construct(array|string|null $ranges = [])
	{
		$this->ranges = self::normaliseList($ranges);
	}

	/**
	 * Create an instance from the application configuration.
	 *
	 * @param   Container  $container  The application container.
	 *
	 * @return  self
	 * @since   1.4.0
	 */
	public static function fromConfig(Container $container): self
	{
		return new self($container->appConfig->get('forbidden_ip_ranges', self::DEFAULT_RANGES));
	}

	/**
	 * Normalise a raw configuration value into a clean list of range expressions.
	 *
	 * Accepts an array of rows (as posted by the repeatable form control), or a newline / comma separated string (as
	 * accepted by the CLI). Empty rows are discarded and duplicates are removed.
	 *
	 * @param   array<string>|string|null  $ranges  The raw value.
	 *
	 * @return  array<string>
	 * @since   1.4.0
	 */
	public static function normaliseList(array|string|null $ranges): array
	{
		if ($ranges === null)
		{
			return [];
		}

		if (is_string($ranges))
		{
			$ranges = preg_split('/[\r\n,]+/', $ranges) ?: [];
		}

		$ranges = array_map(fn($x) => trim((string) $x), $ranges);
		$ranges = array_filter($ranges, fn($x) => $x !== '');

		return array_values(array_unique($ranges));
	}

	/**
	 * Is the given string a syntactically valid IP range expression?
	 *
	 * This is a pure syntax check; it performs no network access. It is used to validate operator input in Global
	 * Configuration so that a typo cannot silently create a rule which never matches anything.
	 *
	 * @param   string  $expression  The expression to validate.
	 *
	 * @return  bool
	 * @since   1.4.0
	 */
	public static function isValidExpression(string $expression): bool
	{
		$expression = trim($expression);

		if ($expression === '')
		{
			return false;
		}

		// Inclusive range, e.g. 192.168.1.1-192.168.1.255
		if (str_contains($expression, '-'))
		{
			[$from, $to] = explode('-', $expression, 2);

			return self::isValidAddress(trim($from))
				&& self::isValidAddress(trim($to))
				&& (self::isIPv6(trim($from)) === self::isIPv6(trim($to)));
		}

		// CIDR block or netmask, e.g. 192.168.1.0/24 or 192.168.1.0/255.255.255.0
		if (str_contains($expression, '/'))
		{
			[$net, $mask] = explode('/', $expression, 2);
			$net  = trim($net);
			$mask = trim($mask);

			if (!self::isValidAddress($net) || $mask === '')
			{
				return false;
			}

			// Netmask notation, e.g. /255.255.255.0 — only meaningful for IPv4
			if (str_contains($mask, '.'))
			{
				return !self::isIPv6($net)
					&& filter_var($mask, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
			}

			// Prefix length notation, e.g. /24
			if (!preg_match('/^\d+$/', $mask))
			{
				return false;
			}

			return ((int) $mask) <= (self::isIPv6($net) ? 128 : 32);
		}

		// Bare address
		return self::isValidAddress($expression);
	}

	/**
	 * Is the range list empty, i.e. is the policy disabled?
	 *
	 * @return  bool
	 * @since   1.4.0
	 */
	public function isEmpty(): bool
	{
		return empty($this->ranges);
	}

	/**
	 * Get the configured range expressions.
	 *
	 * @return  array<string>
	 * @since   1.4.0
	 */
	public function getRanges(): array
	{
		return $this->ranges;
	}

	/**
	 * Is this IP address inside any of the forbidden ranges?
	 *
	 * This is a pure check; it performs no network access.
	 *
	 * @param   string  $ip  The IP address to check.
	 *
	 * @return  bool
	 * @since   1.4.0
	 */
	public function isForbiddenIp(string $ip): bool
	{
		if ($this->isEmpty())
		{
			return false;
		}

		$ip = self::normaliseAddress($ip);

		if (!self::isValidAddress($ip))
		{
			return false;
		}

		if (Ip::IPinList($ip, $this->ranges) === true)
		{
			return true;
		}

		// An IPv4-mapped IPv6 address (::ffff:a.b.c.d) connects to the IPv4 address it contains.
		$packed = (string) inet_pton($ip);

		// Unspecified destinations can be routed to the local machine.
		if ($packed === str_repeat("\0", 4) || $packed === str_repeat("\0", 16))
		{
			return Ip::IPinList('127.0.0.1', $this->ranges) === true || Ip::IPinList('::1', $this->ranges) === true;
		}

		if (strlen($packed) !== 16)
		{
			return false;
		}

		/**
		 * The same applies to the IPv4-compatible form (::a.b.c.d) and to the well-known NAT64 prefix (64:ff9b::/96),
		 * whose gateway forwards to the IPv4 address. ::1 is an IPv6 address of its own, not 0.0.0.1.
		 */
		$embedding = [
			str_repeat("\0", 10) . "\xff\xff", str_repeat("\0", 12), "\x00\x64\xff\x9b" . str_repeat("\0", 8),
		];
		$isLoopback6 = $packed === str_repeat("\0", 15) . "\x01";

		foreach ($isLoopback6 ? [] : $embedding as $prefix)
		{
			if (str_starts_with($packed, $prefix))
			{
				return $this->isForbiddenIp(inet_ntop(substr($packed, 12)));
			}
		}

		return false;
	}

	/**
	 * Is this host forbidden?
	 *
	 * If the host is an IP address literal it is checked directly. Otherwise it is resolved through DNS and **every**
	 * resulting address is checked, so that a round-robin record mixing permitted and forbidden addresses cannot be
	 * used to slip through.
	 *
	 * A host which cannot be resolved is *not* considered forbidden. Refusing to save an unresolvable host would make
	 * the save path depend on DNS availability, so that a transient resolver failure would block legitimate edits. The
	 * connection-time enforcement applies the same rule to proxied requests; direct connections are only made to
	 * the addresses returned by resolveForConnection().
	 *
	 * @param   string  $host  The host name or IP address literal.
	 *
	 * @return  bool
	 * @since   1.4.0
	 */
	public function isForbiddenHost(string $host): bool
	{
		if ($this->isEmpty())
		{
			return false;
		}

		foreach ($this->resolveHost($host) as $ip)
		{
			if ($this->isForbiddenIp($ip))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Forget all resolved host names.
	 */
	public static function clearResolverCache(): void
	{
		self::$resolved = [];
		self::$checked  = [];
	}

	/**
	 * Resolve a host name to all addresses any source knows for it. This is what a host is checked against when it is
	 * not this process which connects to it.
	 *
	 * An IP address literal resolves to itself without any network access.
	 *
	 * @param   string  $host  The host name or IP address literal.
	 *
	 * @return  array<string>  The resolved addresses; empty if the host cannot be resolved.
	 * @since   1.4.0
	 */
	public function resolveHost(string $host): array
	{
		$host = self::canonicalHost($host);

		return $this->fixedAddresses($host)
			?? $this->cached(self::$checked, $host, self::RESOLVER_FAILURE_TTL)
			?? $this->remember(self::$checked, $host, $this->lookupHost($host));
	}

	/**
	 * The addresses a direct connection to this host may go to.
	 *
	 * These are the addresses the system itself would connect to. Sources are not mixed: with split DNS, an address
	 * from the public DNS could belong to a different server.
	 *
	 * @param   string  $host  The host name or IP address literal.
	 *
	 * @return  array<string>  The addresses; empty if the host cannot be resolved.
	 * @since   __DEPLOY_VERSION__
	 */
	public function resolveForConnection(string $host): array
	{
		$host  = self::canonicalHost($host);
		$known = $this->fixedAddresses($host)
			?? $this->cached(self::$resolved, $host, self::DIRECT_RESOLVER_FAILURE_TTL);

		if ($known !== null)
		{
			return $known;
		}

		// A connection is about to be refused when there is no address: ask once more before doing that.
		return $this->remember(
			self::$resolved, $host, $this->lookupConnectionHost($host) ?: $this->lookupConnectionHost($host)
		);
	}

	/**
	 * The addresses which need no lookup, or NULL.
	 */
	private function fixedAddresses(string $host): ?array
	{
		if ($host === '')
		{
			return [];
		}

		// An IP address literal resolves to itself.
		if (self::isValidAddress($host))
		{
			return [$host];
		}

		// Names under localhost are always the loopback interface (RFC 6761).
		$name = rtrim($host, '.');

		if ($name === 'localhost' || str_ends_with($name, '.localhost'))
		{
			return ['127.0.0.1', '::1'];
		}

		return null;
	}

	/**
	 * Only the addresses are remembered, never the verdict: the ranges may change at any time.
	 */
	private function cached(array $cache, string $host, int $failureTtl): ?array
	{
		if (!isset($cache[$host]))
		{
			return null;
		}

		[$lookedUp, $addresses] = $cache[$host];

		return $this->now() - $lookedUp < ($addresses === [] ? $failureTtl : self::RESOLVER_TTL) ? $addresses : null;
	}

	private function remember(array &$cache, string $host, array $addresses): array
	{
		$cache[$host] = [$this->now(), $addresses];

		return $addresses;
	}

	protected function now(): int
	{
		return time();
	}

	/**
	 * Ask every source for the addresses of a host name.
	 *
	 * @return  array<string>
	 */
	protected function lookupHost(string $host): array
	{
		return array_values(
			array_unique(
				array_merge(
					$this->ipv4Addresses($host), $this->ipv6Addresses($host), $this->systemAddresses($host) ?? []
				)
			)
		);
	}

	/**
	 * Look up the addresses to connect to.
	 *
	 * With the sockets extension this is the system resolver, which the transport would use too. Without it, the hosts
	 * file, else the IPv4 addresses, else the IPv6 addresses of the DNS.
	 *
	 * @return  array<string>
	 */
	protected function lookupConnectionHost(string $host): array
	{
		return $this->systemAddresses($host)
			?? ($this->hostsFileAddresses($host)
				?: ($this->ipv4Addresses($host) ?: $this->ipv6Addresses($host)));
	}

	/**
	 * The system resolver's answer, or NULL when it cannot be asked (no sockets extension).
	 */
	protected function systemAddresses(string $host): ?array
	{
		if (!function_exists('socket_addrinfo_lookup'))
		{
			return null;
		}

		$addresses = [];

		foreach (@socket_addrinfo_lookup($host, null, ['ai_socktype' => SOCK_STREAM]) ?: [] as $info)
		{
			$address     = socket_addrinfo_explain($info)['ai_addr'];
			$addresses[] = $address['sin_addr'] ?? $address['sin6_addr'] ?? '';
		}

		return array_values(array_unique(array_filter($addresses)));
	}

	protected function ipv4Addresses(string $host): array
	{
		return @gethostbynamel($host) ?: [];
	}

	protected function ipv6Addresses(string $host): array
	{
		if (!function_exists('dns_get_record'))
		{
			return [];
		}

		return array_values(array_filter(array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6')));
	}

	protected function hostsFile(): string
	{
		return PHP_OS_FAMILY === 'Windows'
			? getenv('SystemRoot') . '\\System32\\drivers\\etc\\hosts'
			: '/etc/hosts';
	}

	/**
	 * The addresses the hosts file has for a name. gethostbynamel() reports an entry for ::1 as 127.0.0.1.
	 */
	private function hostsFileAddresses(string $host): array
	{
		$name      = strtolower(rtrim($host, '.'));
		$addresses = [];

		// The file may be out of reach, e.g. because of open_basedir.
		foreach (@file($this->hostsFile(), FILE_IGNORE_NEW_LINES) ?: [] as $line)
		{
			$fields  = preg_split('/\s+/', trim(explode('#', $line, 2)[0]), -1, PREG_SPLIT_NO_EMPTY);
			$address = array_shift($fields) ?? '';

			if (self::isValidAddress($address) && in_array($name, array_map('strtolower', $fields), true))
			{
				$addresses[] = $address;
			}
		}

		return array_values(array_unique($addresses));
	}

	/**
	 * The form of a host in which it is checked, resolved and connected to.
	 *
	 * In addition to the normalisation of address spellings, an internationalised name is converted to its ASCII
	 * (A-label) form. Returns an empty string for a name which cannot be converted.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function canonicalHost(string $host): string
	{
		$host = self::normaliseAddress($host);

		if (preg_match('/[^\x00-\x7F]/', $host) !== 1)
		{
			return $host;
		}

		$ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

		return $ascii === false ? '' : strtolower($ascii);
	}

	/**
	 * Bring a host or address to the form the HTTP library will connect to.
	 *
	 * Percent-encoding and an IPv6 zone identifier are removed, and the numeric IPv4 spellings accepted by inet_aton
	 * (a single number, hexadecimal, octal, fewer than four parts) become dotted decimal.
	 *
	 * @param   string  $address  The host or address.
	 *
	 * @return  string
	 * @since   __DEPLOY_VERSION__
	 */
	private static function normaliseAddress(string $address): string
	{
		$address = self::unwrapAddress(rawurldecode(trim($address)));

		if (str_contains($address, ':'))
		{
			return explode('%', $address, 2)[0];
		}

		if (!preg_match('/^(?:0x[0-9a-f]+|\d+)(?:\.(?:0x[0-9a-f]+|\d+)){0,3}$/i', $address))
		{
			return $address;
		}

		$parts = array_map(fn(string $part) => intval($part, 0), explode('.', $address));
		$last  = array_pop($parts);

		if ($last >= 256 ** (4 - count($parts)) || ($parts !== [] && max($parts) > 255))
		{
			return $address;
		}

		foreach ($parts as $index => $part)
		{
			$last += $part << (24 - 8 * $index);
		}

		return long2ip($last);
	}

	/**
	 * Strip the square brackets from a bracketed IPv6 literal, e.g. [::1] becomes ::1.
	 *
	 * @param   string  $address  The address.
	 *
	 * @return  string
	 * @since   1.4.0
	 */
	private static function unwrapAddress(string $address): string
	{
		$address = trim($address);

		if (str_starts_with($address, '[') && str_ends_with($address, ']'))
		{
			return substr($address, 1, -1);
		}

		return $address;
	}

	/**
	 * Is this a valid IPv4 or IPv6 address literal?
	 *
	 * @param   string  $address  The address to check.
	 *
	 * @return  bool
	 * @since   1.4.0
	 */
	private static function isValidAddress(string $address): bool
	{
		return filter_var($address, FILTER_VALIDATE_IP) !== false;
	}

	/**
	 * Is this an IPv6 address literal?
	 *
	 * @param   string  $address  The address to check.
	 *
	 * @return  bool
	 * @since   1.4.0
	 */
	private static function isIPv6(string $address): bool
	{
		return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
	}
}
