<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Policy\Runtime;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\PermissionSet;
use OCA\Libresign\Db\PermissionSetMapper;
use OCA\Libresign\Service\Policy\Model\PolicyLayer;
use OCA\Libresign\Service\Policy\Provider\DocMdp\DocMdpPolicy;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Provider\Signature\SignatureFlowPolicy;
use OCA\Libresign\Service\Policy\Runtime\PolicySource;
use OCA\Libresign\Vendor\Symfony\Component\Process\InputStream;
use OCA\Libresign\Vendor\Symfony\Component\Process\Process;
use OCP\AppFramework\App;
use OCP\AppFramework\Db\Entity;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

/** All the rules of a group are stored together, so a save must not undo another one. */
#[Group('DB')]
final class ConcurrentGroupPolicyTest extends \Test\TestCase {
	/** @var list<string> */
	private const array POLICIES = [FooterPolicy::KEY, DocMdpPolicy::KEY, SignatureFlowPolicy::KEY];

	private PolicySource $source;
	private string $group;
	private ?\Closure $beforeUpdate = null;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->overwriteService(PermissionSetMapper::class, new class(Server::get(IDBConnection::class), fn () => $this->runBeforeUpdate()) extends PermissionSetMapper {
			public function __construct(
				IDBConnection $db,
				private readonly \Closure $beforeUpdate,
			) {
				parent::__construct($db);
				$this->entityClass = PermissionSet::class;
			}

			#[\Override]
			public function update(Entity $entity): Entity {
				($this->beforeUpdate)();
				return parent::update($entity);
			}
		});
		$this->source = (new App(Application::APP_ID))->getContainer()->resolve(PolicySource::class);
		$this->group = $this->getUniqueID('concurrent-policies-');
		$this->source->saveGroupPolicy(FooterPolicy::KEY, $this->group, '{"enabled":true}', true, true);
	}

	#[\Override]
	protected function tearDown(): void {
		$this->beforeUpdate = null;
		foreach (self::POLICIES as $policyKey) {
			$this->source->clearGroupPolicy($policyKey, $this->group);
		}
		parent::tearDown();
	}

	/** @return array<string, array{string, string, list<mixed>, list<string>}> */
	public static function providerOtherRequests(): array {
		return [
			'saves another policy' => ['saveGroupPolicy', SignatureFlowPolicy::KEY, ['parallel', true, true], [FooterPolicy::KEY, DocMdpPolicy::KEY, SignatureFlowPolicy::KEY]],
			'removes another policy' => ['clearGroupPolicy', FooterPolicy::KEY, [], [DocMdpPolicy::KEY]],
		];
	}

	/**
	 * @param list<mixed> $arguments
	 * @param list<string> $expectedPolicies
	 */
	#[DataProvider('providerOtherRequests')]
	public function testSaveIsKeptWhenAnotherRequestChangesTheSameGroup(string $method, string $policyKey, array $arguments, array $expectedPolicies): void {
		$input = new InputStream();
		$otherRequest = $this->startOtherRequest($input, $method, [$policyKey, $this->group, ...$arguments]);

		// The other request tries its change after this one has read the rules and before it writes them.
		$changed = false;
		$this->beforeUpdate = function () use ($otherRequest, $input, &$changed): void {
			$changed = $this->tryChange($otherRequest, $input);
		};
		$this->source->saveGroupPolicy(DocMdpPolicy::KEY, $this->group, 2, true, true);

		// If it had to wait for the lock, it can go on now.
		$changed = $changed || $this->tryChange($otherRequest, $input);
		$input->close();
		$otherRequest->wait();

		$this->assertTrue($changed, $otherRequest->getErrorOutput());
		$this->assertSame($expectedPolicies, $this->getStoredPolicies());
	}

	/** A system admin can save the rule after the group admin was allowed to remove it. */
	#[TestWith([true, [DocMdpPolicy::KEY]])]
	#[TestWith([false, []])]
	public function testGroupAdminOnlyRemovesTheRuleOfAGroupAdmin(bool $savedBySystemAdmin, array $expectedPolicies): void {
		$this->source->clearGroupPolicy(FooterPolicy::KEY, $this->group);
		$this->source->saveGroupPolicy(DocMdpPolicy::KEY, $this->group, 2, true, $savedBySystemAdmin);

		$this->source->clearGroupPolicy(DocMdpPolicy::KEY, $this->group, true);

		$this->assertSame($expectedPolicies, $this->getStoredPolicies());
	}

	private function runBeforeUpdate(): void {
		if ($this->beforeUpdate instanceof \Closure) {
			($this->beforeUpdate)();
		}
	}

	/** @return list<string> */
	private function getStoredPolicies(): array {
		return array_values(array_filter(
			self::POLICIES,
			fn (string $policyKey): bool => $this->source->loadGroupPolicyConfig($policyKey, $this->group) instanceof PolicyLayer,
		));
	}

	/**
	 * Boots Nextcloud in another process, which tries the change once for each line it receives.
	 *
	 * @param list<mixed> $arguments
	 */
	private function startOtherRequest(InputStream $input, string $method, array $arguments): Process {
		$process = new Process(
			[PHP_BINARY, __DIR__ . '/change-group-policy.php', \OC::$SERVERROOT, $method, json_encode($arguments, JSON_THROW_ON_ERROR)],
			input: $input,
		);
		$process->setTimeout(60);
		$process->start();
		$this->assertSame('ready', $this->readAnswer($process));
		return $process;
	}

	private function tryChange(Process $otherRequest, InputStream $input): bool {
		$input->write("change\n");
		return $this->readAnswer($otherRequest) === 'changed';
	}

	private function readAnswer(Process $process): string {
		$answer = '';
		$process->waitUntil(static function (string $type, string $output) use (&$answer): bool {
			$answer .= $type === Process::OUT ? $output : '';
			return str_ends_with($answer, "\n");
		});
		$this->assertStringEndsWith("\n", $answer, $process->getErrorOutput());
		return trim($answer);
	}
}
