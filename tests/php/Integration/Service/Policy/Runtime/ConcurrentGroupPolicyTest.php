<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Policy\Runtime;

use OCA\Libresign\Service\Policy\Model\PolicyLayer;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Provider\Signature\SignatureFlowPolicy;
use OCA\Libresign\Service\Policy\Runtime\PolicySource;
use OCA\Libresign\Vendor\Symfony\Component\Process\InputStream;
use OCA\Libresign\Vendor\Symfony\Component\Process\Process;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** All the rules of a group are stored together, so a save must not undo another one. */
#[Group('DB')]
final class ConcurrentGroupPolicyTest extends \Test\TestCase {
	private const string GROUP = 'concurrent-policies';
	/** @var list<string> */
	private const array POLICIES = [FooterPolicy::KEY, DocMdpPolicy::KEY, SignatureFlowPolicy::KEY];

	private PolicySource $source;
	private IDBConnection $db;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->source = Server::get(PolicySource::class);
		$this->db = Server::get(IDBConnection::class);
		$this->source->saveGroupPolicy(FooterPolicy::KEY, self::GROUP, '{"enabled":true}', true, true);
	}

	#[\Override]
	protected function tearDown(): void {
		foreach (self::POLICIES as $policyKey) {
			$this->source->clearGroupPolicy($policyKey, self::GROUP);
		}
		parent::tearDown();
	}

	/** @return array<string, array{string, list<string>}> */
	public static function providerOtherRequests(): array {
		return [
			'saves another policy' => ["saveGroupPolicy('" . SignatureFlowPolicy::KEY . "', '" . self::GROUP . "', 'parallel', true, true)", [FooterPolicy::KEY, DocMdpPolicy::KEY, SignatureFlowPolicy::KEY]],
			'removes another policy' => ["clearGroupPolicy('" . FooterPolicy::KEY . "', '" . self::GROUP . "')", [DocMdpPolicy::KEY]],
		];
	}

	/** @param list<string> $expectedPolicies */
	#[DataProvider('providerOtherRequests')]
	public function testSaveIsKeptWhenAnotherRequestChangesTheSameGroup(string $change, array $expectedPolicies): void {
		$startChange = new InputStream();
		$otherRequest = $this->prepareOtherRequest($change, $startChange);

		$this->db->beginTransaction();
		try {
			$this->source->saveGroupPolicy(DocMdpPolicy::KEY, self::GROUP, 2, true, true);
			$startChange->write("start\n");
			$startChange->close();
			// Enough for the other request to reach the database, where it waits for the commit.
			usleep(300_000);
			$this->assertTrue($otherRequest->isRunning(), $otherRequest->getErrorOutput());
		} finally {
			$this->db->commit();
		}
		$otherRequest->wait();

		$this->assertSame(0, $otherRequest->getExitCode(), $otherRequest->getErrorOutput());
		$this->assertSame($expectedPolicies, $this->getStoredPolicies());
	}

	/** @return list<string> */
	private function getStoredPolicies(): array {
		return array_values(array_filter(
			self::POLICIES,
			fn (string $policyKey): bool => $this->source->loadGroupPolicyConfig($policyKey, self::GROUP) instanceof PolicyLayer,
		));
	}

	/** Boots Nextcloud in another process, which changes the policy once it receives a line. */
	private function prepareOtherRequest(string $change, InputStream $startChange): Process {
		$script = 'require ' . var_export(\OC::$SERVERROOT . '/lib/base.php', true) . ';'
			. '\OCP\Server::get(\OCP\App\IAppManager::class)->loadApp("libresign");'
			. '$source = \OCP\Server::get(\\' . PolicySource::class . '::class);'
			. '$source->loadGroupPolicyConfig("' . FooterPolicy::KEY . '", "' . self::GROUP . '");'
			. 'fwrite(STDOUT, "ready"); fgets(STDIN);'
			. '$source->' . $change . ';';
		$process = new Process([PHP_BINARY, '-r', $script], input: $startChange);
		$process->setTimeout(30);
		$process->start();
		$process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'ready'));
		return $process;
	}
}
