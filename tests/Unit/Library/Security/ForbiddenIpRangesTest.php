<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\Security;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Security\ForbiddenIpRanges;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Pure-unit tests for {@see ForbiddenIpRanges}.
 *
 * These tests never touch the network. Host resolution is covered by the integration suite.
 *
 * @since  1.4.0
 */
class ForbiddenIpRangesTest extends AbstractUnitTestCase
{
	public function testRcUnspecifiedAddressesRespectLoopbackPolicy(): void
	{
		$ranges = new ForbiddenIpRanges(['127.0.0.0/8', '::1']);

		foreach (['0.0.0.0', '::', '0:0:0:0:0:0:0:0', '::ffff:0.0.0.0'] as $address)
		{
			$this->assertTrue($ranges->isForbiddenIp($address), $address);
		}
	}

	public function testEmptyByDefault(): void
	{
		$ranges = new ForbiddenIpRanges();

		$this->assertTrue($ranges->isEmpty());
		$this->assertSame([], $ranges->getRanges());
	}

	/**
	 * The policy is disabled by default: with no ranges configured nothing is forbidden.
	 */
	public function testEmptyListForbidsNothing(): void
	{
		$ranges = new ForbiddenIpRanges([]);

		$this->assertFalse($ranges->isForbiddenIp('127.0.0.1'));
		$this->assertFalse($ranges->isForbiddenIp('169.254.169.254'));
		$this->assertFalse($ranges->isForbiddenIp('::1'));
	}

	public function testNormaliseListFromArray(): void
	{
		$ranges = new ForbiddenIpRanges(['  10.0.0.1 ', '', '10.0.0.1', '192.168.1.0/24']);

		$this->assertSame(['10.0.0.1', '192.168.1.0/24'], $ranges->getRanges());
	}

	public function testNormaliseListFromString(): void
	{
		$ranges = new ForbiddenIpRanges("10.0.0.1\n192.168.1.0/24,  172.16.0.0/12 \n\n");

		$this->assertSame(['10.0.0.1', '192.168.1.0/24', '172.16.0.0/12'], $ranges->getRanges());
	}

	/**
	 * The .env / CLI form is a single comma-separated string. This is the exact example documented in .env.dist, so
	 * if the accepted syntax ever changes this test fails and the documentation gets fixed with it.
	 */
	public function testEnvStyleCommaSeparatedValueWorks(): void
	{
		$ranges = new ForbiddenIpRanges('127.0.0.0/8,169.254.0.0/16,::1');

		$this->assertSame(['127.0.0.0/8', '169.254.0.0/16', '::1'], $ranges->getRanges());

		$this->assertTrue($ranges->isForbiddenIp('127.0.0.1'));
		$this->assertTrue($ranges->isForbiddenIp('169.254.169.254'));
		$this->assertTrue($ranges->isForbiddenIp('::1'));
		$this->assertFalse($ranges->isForbiddenIp('93.184.216.34'));
	}

	public function testNormaliseListFromNull(): void
	{
		$this->assertSame([], (new ForbiddenIpRanges(null))->getRanges());
	}

	#[DataProvider('validExpressionProvider')]
	public function testValidExpressions(string $expression): void
	{
		$this->assertTrue(
			ForbiddenIpRanges::isValidExpression($expression),
			sprintf('Expression "%s" should be valid', $expression)
		);
	}

	public static function validExpressionProvider(): array
	{
		return [
			'single IPv4'      => ['192.168.1.1'],
			'single IPv6'      => ['::1'],
			'full IPv6'        => ['fd00:ec2::254'],
			'IPv4 range'       => ['192.168.1.1-192.168.1.255'],
			'IPv6 range'       => ['fd00::1-fd00::ffff'],
			'IPv4 CIDR'        => ['192.168.1.0/24'],
			'IPv4 CIDR zero'   => ['0.0.0.0/0'],
			'IPv4 CIDR 32'     => ['192.168.1.1/32'],
			'IPv6 CIDR'        => ['fd00::/8'],
			'IPv6 CIDR 128'    => ['::1/128'],
			'IPv4 netmask'     => ['192.168.1.1/255.255.255.0'],
			'whitespace'       => ['  10.0.0.1  '],
		];
	}

	#[DataProvider('invalidExpressionProvider')]
	public function testInvalidExpressions(string $expression): void
	{
		$this->assertFalse(
			ForbiddenIpRanges::isValidExpression($expression),
			sprintf('Expression "%s" should be invalid', $expression)
		);
	}

	public static function invalidExpressionProvider(): array
	{
		return [
			'empty'                 => [''],
			'whitespace only'       => ['   '],
			'host name'             => ['example.com'],
			'garbage'               => ['not an ip'],
			'octet out of range'    => ['192.168.1.256'],
			'truncated'             => ['192.168.1'],
			'IPv4 prefix too big'   => ['192.168.1.0/33'],
			'IPv6 prefix too big'   => ['fd00::/129'],
			'non numeric prefix'    => ['192.168.1.0/abc'],
			'empty prefix'          => ['192.168.1.0/'],
			'bad netmask'           => ['192.168.1.0/255.255.255.999'],
			'netmask on IPv6'       => ['fd00::/255.255.255.0'],
			'range mixing families' => ['192.168.1.1-fd00::1'],
			'range bad endpoint'    => ['192.168.1.1-nonsense'],
			'CIDR bad network'      => ['nonsense/24'],
		];
	}

	#[DataProvider('matchProvider')]
	public function testMatching(array $configuredRanges, string $ip, bool $expected): void
	{
		$ranges = new ForbiddenIpRanges($configuredRanges);

		$this->assertSame(
			$expected,
			$ranges->isForbiddenIp($ip),
			sprintf('IP %s against %s', $ip, implode(', ', $configuredRanges))
		);
	}

	public static function matchProvider(): array
	{
		return [
			'exact IPv4 hit'          => [['127.0.0.1'], '127.0.0.1', true],
			'exact IPv4 miss'         => [['127.0.0.1'], '127.0.0.2', false],
			'CIDR hit'                => [['192.168.1.0/24'], '192.168.1.77', true],
			'CIDR miss'               => [['192.168.1.0/24'], '192.168.2.77', false],
			'CIDR /8 hit'             => [['10.0.0.0/8'], '10.11.12.13', true],
			'CIDR /8 miss'            => [['10.0.0.0/8'], '11.0.0.1', false],
			'RFC1918 172 hit'         => [['172.16.0.0/12'], '172.20.1.1', true],
			'RFC1918 172 miss'        => [['172.16.0.0/12'], '172.32.1.1', false],
			'range hit lower bound'   => [['192.168.1.10-192.168.1.20'], '192.168.1.10', true],
			'range hit upper bound'   => [['192.168.1.10-192.168.1.20'], '192.168.1.20', true],
			'range hit middle'        => [['192.168.1.10-192.168.1.20'], '192.168.1.15', true],
			'range miss below'        => [['192.168.1.10-192.168.1.20'], '192.168.1.9', false],
			'range miss above'        => [['192.168.1.10-192.168.1.20'], '192.168.1.21', false],
			'netmask hit'             => [['192.168.1.0/255.255.255.0'], '192.168.1.5', true],
			'netmask miss'            => [['192.168.1.0/255.255.255.0'], '192.168.5.1', false],
			'metadata endpoint'       => [['169.254.169.254'], '169.254.169.254', true],
			'link local block'        => [['169.254.0.0/16'], '169.254.169.254', true],
			'IPv6 loopback hit'       => [['::1'], '::1', true],
			'IPv6 bracketed literal'  => [['::1'], '[::1]', true],
			'IPv6 CIDR hit'           => [['fd00::/8'], 'fd00::1234', true],
			'IPv6 CIDR miss'          => [['fd00::/8'], '2001:db8::1', false],
			'IPv6 metadata endpoint'  => [['fd00:ec2::254'], 'fd00:ec2::254', true],
			'multiple ranges, second' => [['10.0.0.0/8', '192.168.0.0/16'], '192.168.1.1', true],
			'multiple ranges, none'   => [['10.0.0.0/8', '192.168.0.0/16'], '8.8.8.8', false],
			'IPv4 not matched by v6'  => [['fd00::/8'], '192.168.1.1', false],
			'IPv6 not matched by v4'  => [['192.168.0.0/16'], 'fd00::1', false],
			'invalid input is safe'   => [['10.0.0.0/8'], 'not-an-ip', false],
			'empty input is safe'     => [['10.0.0.0/8'], '', false],
		];
	}

	/**
	 * An IP address literal must resolve to itself without any network access.
	 */
	public function testResolveHostWithIpLiteral(): void
	{
		$ranges = new ForbiddenIpRanges(['10.0.0.0/8']);

		$this->assertSame(['192.168.1.1'], $ranges->resolveHost('192.168.1.1'));
		$this->assertSame(['::1'], $ranges->resolveHost('::1'));
		$this->assertSame(['::1'], $ranges->resolveHost('[::1]'));
	}

	public function testResolveHostWithEmptyInput(): void
	{
		$this->assertSame([], (new ForbiddenIpRanges(['10.0.0.0/8']))->resolveHost('   '));
	}

	/**
	 * An IP literal host is checked directly, with no DNS lookup involved.
	 */
	public function testIsForbiddenHostWithIpLiteral(): void
	{
		$ranges = new ForbiddenIpRanges(['10.0.0.0/8', '::1']);

		$this->assertTrue($ranges->isForbiddenHost('10.1.2.3'));
		$this->assertTrue($ranges->isForbiddenHost('[::1]'));
		$this->assertFalse($ranges->isForbiddenHost('8.8.8.8'));
	}

	/**
	 * With the policy disabled no host is forbidden, and no DNS lookup is attempted.
	 */
	public function testIsForbiddenHostShortCircuitsWhenDisabled(): void
	{
		$ranges = new ForbiddenIpRanges([]);

		$this->assertFalse($ranges->isForbiddenHost('this-host-does-not-exist.invalid'));
	}

	/**
	 * An unresolvable host is not forbidden: validation fails open so that a transient DNS failure cannot block
	 * legitimate edits. Connection-time enforcement catches it later.
	 */
	public function testUnresolvableHostFailsOpen(): void
	{
		$ranges = new ForbiddenIpRanges(['10.0.0.0/8']);

		$this->assertFalse($ranges->isForbiddenHost('this-host-does-not-exist.invalid'));
	}

	/**
	 * Spellings which the HTTP library connects to the link-local address must be recognised as that address.
	 */
	public static function linkLocalSpellingProvider(): array
	{
		return [
			'mapped, dotted'   => ['::ffff:169.254.169.254'],
			'mapped, hex'      => ['[::ffff:a9fe:a9fe]'],
			'single number'    => ['2852039166'],
			'hexadecimal'      => ['0xa9fea9fe'],
			'octal'            => ['0251.0376.0251.0376'],
			'three parts'      => ['169.254.43518'],
			'percent-encoded'  => ['169%2e254.169.254'],
			'IPv6 zone'        => ['[fe80::1%25eth0]'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('linkLocalSpellingProvider')]
	public function testAlternativeSpellingsOfAForbiddenAddress(string $host): void
	{
		$ranges = new ForbiddenIpRanges(['169.254.0.0/16', 'fe80::/10']);

		$this->assertTrue($ranges->isForbiddenHost($host));
	}

	public function testMappedRangesDeclaredByTheOperatorStillMatch(): void
	{
		$ranges = new ForbiddenIpRanges(['::ffff:0:0/96']);

		$this->assertTrue($ranges->isForbiddenIp('::ffff:10.0.0.1'));
	}

	private function countingRanges(array $answer): ForbiddenIpRanges
	{
		return new class(['192.0.2.0/24'], $answer) extends ForbiddenIpRanges {
			public int $lookups = 0;

			public int $time = 1000000;

			public function __construct(array $ranges, private array $answer)
			{
				parent::__construct($ranges);
			}

			protected function lookupHost(string $host): array
			{
				$this->lookups++;

				return $this->answer;
			}

			protected function lookupConnectionHost(string $host): array
			{
				return $this->lookupHost($host);
			}

			protected function now(): int
			{
				return $this->time;
			}
		};
	}

	public function testResolvedAddressesAreRememberedButNotTheVerdict(): void
	{
		ForbiddenIpRanges::clearResolverCache();
		$first  = $this->countingRanges(['192.0.2.1']);
		$second = $this->countingRanges(['198.51.100.1']);

		$this->assertTrue($first->isForbiddenHost('cached.example.test'));
		$this->assertTrue($first->isForbiddenHost('cached.example.test'));
		$this->assertSame(1, $first->lookups);
		// Another instance reuses the addresses and applies its own ranges to them.
		$this->assertTrue($second->isForbiddenHost('cached.example.test'));
		$this->assertSame(0, $second->lookups);

		ForbiddenIpRanges::clearResolverCache();
		$this->assertFalse($second->isForbiddenHost('cached.example.test'));
		ForbiddenIpRanges::clearResolverCache();
	}

	public function testDirectConnectionsForgetAFailedLookupSooner(): void
	{
		ForbiddenIpRanges::clearResolverCache();
		$ranges = $this->countingRanges([]);

		// A fresh failure is asked about twice before it is believed.
		$ranges->resolveForConnection('gone.example.test');
		$ranges->time += 9;
		$ranges->resolveForConnection('gone.example.test');
		$this->assertSame(2, $ranges->lookups);
		$ranges->time += 1;
		$ranges->resolveForConnection('gone.example.test');
		$this->assertSame(4, $ranges->lookups);

		// Saving and proxied requests believe a failure for longer.
		$ranges->resolveHost('gone.example.test');
		$ranges->time += 299;
		$ranges->resolveHost('gone.example.test');
		$this->assertSame(5, $ranges->lookups);
		ForbiddenIpRanges::clearResolverCache();
	}

	public function testInternationalisedNamesAreLookedUpInTheirAsciiForm(): void
	{
		$this->assertSame('xn--bcher-kva.example', ForbiddenIpRanges::canonicalHost('Bücher.example'));
		$this->assertSame('xn--bcher-kva.example', ForbiddenIpRanges::canonicalHost('b%C3%BCcher.example'));
		$this->assertSame('under_score.example', ForbiddenIpRanges::canonicalHost('under_score.example'));
		$this->assertSame('127.0.0.1', ForbiddenIpRanges::canonicalHost('2130706433'));
	}

	/**
	 * The sources of addresses, each replaced. NULL means that the sockets extension is not available.
	 */
	private function sourcedRanges(?array $system, array $ipv4 = [], array $ipv6 = [], string $hosts = ''): ForbiddenIpRanges
	{
		$file = tempnam(sys_get_temp_dir(), 'hosts');
		file_put_contents($file, $hosts);

		return new class(['192.0.2.0/24'], $system, $ipv4, $ipv6, $file) extends ForbiddenIpRanges {
			public function __construct(
				array $ranges, private ?array $system, private array $ipv4, private array $ipv6, private string $file
			)
			{
				parent::__construct($ranges);
			}

			protected function systemAddresses(string $host): ?array
			{
				return $this->system;
			}

			protected function ipv4Addresses(string $host): array
			{
				return $this->ipv4;
			}

			protected function ipv6Addresses(string $host): array
			{
				return $this->ipv6;
			}

			protected function hostsFile(): string
			{
				return $this->file;
			}
		};
	}

	public static function addressSourceProvider(): array
	{
		$hosts = "# comment 10.9.9.9 split.lab\n10.0.0.1\tother.lab Split.Lab # trailing\n::1 localhost six.lab\nfd00::7 v6.lab\n";

		return [
			'system resolution only'          => [['10.0.0.1'], ['10.0.0.2'], ['2001:db8::1'], '', 'a.lab', ['10.0.0.1']],
			'system resolution finds nothing' => [[], ['10.0.0.2'], ['2001:db8::1'], '', 'a.lab', []],
			'hosts entry, not mixed with DNS' => [null, ['10.0.0.1'], ['2001:db8::1'], $hosts, 'split.lab', ['10.0.0.1']],
			'IPv6 loopback in hosts'          => [null, ['127.0.0.1'], [], $hosts, 'six.lab', ['::1']],
			'IPv6 only in hosts'              => [null, [], [], $hosts, 'v6.lab', ['fd00::7']],
			'IPv4 wins over DNS AAAA'         => [null, ['10.0.0.2'], ['2001:db8::1'], $hosts, 'a.lab', ['10.0.0.2']],
			'AAAA when there is no IPv4'      => [null, [], ['2001:db8::1'], $hosts, 'a.lab', ['2001:db8::1']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('addressSourceProvider')]
	public function testAddressSources(
		?array $system, array $ipv4, array $ipv6, string $hosts, string $name, array $expected
	): void
	{
		ForbiddenIpRanges::clearResolverCache();

		$this->assertSame($expected, $this->sourcedRanges($system, $ipv4, $ipv6, $hosts)->resolveForConnection($name));
		ForbiddenIpRanges::clearResolverCache();
	}

	public function testCheckingAHostStillSeesEverySource(): void
	{
		ForbiddenIpRanges::clearResolverCache();
		$ranges = $this->sourcedRanges(null, ['198.51.100.1'], ['192.0.2.6']);

		$this->assertSame(['198.51.100.1'], $ranges->resolveForConnection('both.lab'));
		$this->assertTrue($ranges->isForbiddenHost('both.lab'));
		ForbiddenIpRanges::clearResolverCache();
	}

	public function testLocalhostNamesAreLoopback(): void
	{
		ForbiddenIpRanges::clearResolverCache();
		$ranges = $this->sourcedRanges(['192.0.2.1']);

		foreach (['localhost', 'foo.localhost', 'a.b.localhost.'] as $name)
		{
			$this->assertSame(['127.0.0.1', '::1'], $ranges->resolveForConnection($name), $name);
		}

		$this->assertSame(['192.0.2.1'], $ranges->resolveForConnection('notlocalhost'));
		ForbiddenIpRanges::clearResolverCache();
	}

	public function testAFailedLookupIsRepeatedOnceBeforeAConnectionIsRefused(): void
	{
		ForbiddenIpRanges::clearResolverCache();
		$ranges = new class(['192.0.2.0/24']) extends ForbiddenIpRanges {
			public int $lookups = 0;

			protected function lookupConnectionHost(string $host): array
			{
				return ++$this->lookups === 1 ? [] : ['198.51.100.1'];
			}
		};

		$this->assertSame(['198.51.100.1'], $ranges->resolveForConnection('flaky.example.test'));
		$this->assertSame(2, $ranges->lookups);

		ForbiddenIpRanges::clearResolverCache();
		$gone = new class(['192.0.2.0/24']) extends ForbiddenIpRanges {
			public int $lookups = 0;

			protected function lookupConnectionHost(string $host): array
			{
				$this->lookups++;

				return [];
			}
		};
		$this->assertSame([], $gone->resolveForConnection('gone.example.test'));
		$this->assertSame([], $gone->resolveForConnection('gone.example.test'));
		// The second call believes the failure just found.
		$this->assertSame(2, $gone->lookups);
		ForbiddenIpRanges::clearResolverCache();
	}

	public function testResolvedAddressesExpire(): void
	{
		ForbiddenIpRanges::clearResolverCache();
		$ranges = $this->countingRanges(['198.51.100.1']);

		$ranges->resolveHost('expiring.example.test');
		$ranges->time += 29;
		$ranges->resolveHost('expiring.example.test');
		$this->assertSame(1, $ranges->lookups);

		$ranges->time += 1;
		$ranges->resolveHost('expiring.example.test');
		$this->assertSame(2, $ranges->lookups);
		ForbiddenIpRanges::clearResolverCache();
	}

	public function testAFailedLookupIsNotRepeatedForSomeMinutesForTheSameHostOnly(): void
	{
		ForbiddenIpRanges::clearResolverCache();
		$ranges = $this->countingRanges([]);

		$this->assertSame([], $ranges->resolveHost('missing.example.test'));
		$ranges->time += 299;
		$this->assertSame([], $ranges->resolveHost('missing.example.test'));
		$this->assertSame(1, $ranges->lookups);

		$ranges->resolveHost('other.example.test');
		$this->assertSame(2, $ranges->lookups);

		$ranges->time += 1;
		$ranges->resolveHost('missing.example.test');
		$this->assertSame(3, $ranges->lookups);
		ForbiddenIpRanges::clearResolverCache();
	}

	/** An IPv6 address which carries an IPv4 address is judged by the IPv4 address. */
	public function testEmbeddedIpv4AddressesFollowTheIpv4Ranges(): void
	{
		$ranges = new \Akeeba\Panopticon\Library\Security\ForbiddenIpRanges(['127.0.0.0/8', '10.0.0.0/8']);

		foreach ([
			'::127.0.0.1', '::7f00:1', '[::a00:1]', '64:ff9b::7f00:1', '64:ff9b::10.1.2.3', '::ffff:10.1.2.3',
		] as $forbidden)
		{
			$this->assertTrue($ranges->isForbiddenHost($forbidden), $forbidden);
		}

		foreach (['::8.8.8.8', '64:ff9b::808:808', '64:ff9b::198.51.100.2', '2001:db8::7f00:1', '::1'] as $allowed)
		{
			$this->assertFalse($ranges->isForbiddenHost($allowed), $allowed);
		}
	}
}
