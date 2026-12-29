<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service;

use Closure;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Service\Policy\Provider\Footer\FooterPolicy;
use OCA\Libresign\Service\Policy\Runtime\PolicySource;
use OCA\Libresign\Service\RequestSignatureService;
use OCA\Libresign\Tests\Integration\TestCase;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Sabre\DAV\UUIDUtil;

/**
 * Two people, or two tabs, save the same request at the same time: the second
 * one read the request before the first one finished.
 */
#[Group('DB')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SavingARequestTwiceAtOnceTest extends TestCase {
	private const string WITH_FOOTER = '{"enabled":true}';
	private const string WITHOUT_FOOTER = '{"enabled":false}';

	private IUser $requester;
	private int $nextNodeId = 2000000;

	public function setUp(): void {
		parent::setUp();
		$this->requester = $this->createAccount('simultaneous-requester', 'Requester-Pass-2026!');
		// Requesters may choose the footer.
		Server::get(PolicySource::class)->saveSystemPolicy(FooterPolicy::KEY, self::WITH_FOOTER, true);
	}

	/** @return array<string, array{0: bool}> */
	public static function requestIdentifiers(): array {
		return [
			'by UUID' => [false],
			'by node ID' => [true],
		];
	}

	#[DataProvider('requestIdentifiers')]
	public function testASaveThatStartedBeforeTheRequestWasSentCannotChangeIt(bool $byNodeId): void {
		$file = $this->createFile('file');
		$identifier = $byNodeId ? ['file' => ['nodeId' => $file->getNodeId()]] : ['uuid' => $file->getUuid()];
		$sent = [];
		$this->afterTheNextRead(function () use ($identifier, $file, &$sent): void {
			$this->save([...$identifier, 'status' => FileStatus::ABLE_TO_SIGN->value], self::WITHOUT_FOOTER);
			$sent = $this->stored($file);
		});

		$refused = false;
		try {
			$this->save([...$identifier, 'status' => FileStatus::DRAFT->value], self::WITH_FOOTER);
		} catch (LibresignException) {
			$refused = true;
		}

		$this->assertFalse($this->hasFooter($sent));
		$this->assertTrue($refused, 'The footer of a request that was already sent was changed.');
	}

	public function testSendingAnEnvelopeKeepsWhatWasJustSavedOnItsDocuments(): void {
		$envelope = $this->createFile('envelope');
		$document = $this->createFile('file', $envelope->getId());
		$this->afterTheNextRead(static function () use ($document): void {
			$files = Server::get(FileMapper::class);
			$saved = $files->getByIdForUpdate($document->getId());
			$saved->setMetadata([...$saved->getMetadata() ?? [], 'saved_meanwhile' => true]);
			$files->update($saved);
		}, 'getChildrenFiles');

		$this->save(['uuid' => $envelope->getUuid(), 'status' => FileStatus::ABLE_TO_SIGN->value], self::WITHOUT_FOOTER);

		$stored = $this->stored($document);
		$this->assertTrue($stored['saved_meanwhile'] ?? false);
		$this->assertFalse($this->hasFooter($stored));
	}

	/** Runs the other save once, right after this one read the request. */
	private function afterTheNextRead(Closure $otherSave, ?string $read = null): void {
		$files = new class($otherSave, $read, Server::get(IDBConnection::class), Server::get(IFactory::class)->get('libresign'), Server::get(ICacheFactory::class)) extends FileMapper {
			public function __construct(
				private ?Closure $otherSave,
				private readonly ?string $read,
				IDBConnection $db,
				IL10N $l10n,
				ICacheFactory $cacheFactory,
			) {
				parent::__construct($db, $l10n, $cacheFactory);
				// The server names the entity after the mapper, which has no name here.
				$this->entityClass = File::class;
			}

			#[\Override]
			public function getByUuid(string $uuid): File {
				$read = clone parent::getByUuid($uuid);
				$this->interrupt('getByUuid');
				return $read;
			}

			#[\Override]
			public function getByNodeId(int $nodeId): File {
				$read = clone parent::getByNodeId($nodeId);
				$this->interrupt('getByNodeId');
				return $read;
			}

			#[\Override]
			public function getChildrenFiles(int $parentId): array {
				$read = array_map(static fn (File $file): File => clone $file, parent::getChildrenFiles($parentId));
				$this->interrupt('getChildrenFiles');
				return $read;
			}

			private function interrupt(string $read): void {
				if ($this->otherSave instanceof Closure && ($this->read ?? $read) === $read) {
					$otherSave = $this->otherSave;
					$this->otherSave = null;
					$otherSave();
				}
			}
		};
		$this->overwriteService(FileMapper::class, $files);
	}

	private function save(array $request, string $footer): void {
		Server::get(RequestSignatureService::class)->save([
			...$request,
			'userManager' => $this->requester,
			'signers' => [],
			'policyOverrides' => [FooterPolicy::KEY => $footer],
		]);
	}

	private function createFile(string $nodeType, ?int $envelopeId = null): File {
		$file = new File();
		$file->setUuid(UUIDUtil::getUUID());
		$file->setName($nodeType);
		$file->setNodeId($this->nextNodeId++);
		$file->setUserId($this->requester->getUID());
		$file->setNodeType($nodeType);
		$file->setParentFileId($envelopeId);
		$file->setStatusEnum(FileStatus::DRAFT);
		$file->setCreatedAt(new \DateTime());
		$file->setMetadata([]);
		return Server::get(FileMapper::class)->insert($file);
	}

	/** @return array<string, mixed> */
	private function stored(File $file): array {
		return Server::get(FileMapper::class)->getByIdForUpdate($file->getId())->getMetadata() ?? [];
	}

	/** @param array<string, mixed> $metadata */
	private function hasFooter(array $metadata): bool {
		return json_decode((string)$metadata['policy_snapshot'][FooterPolicy::KEY]['effectiveValue'], true)['enabled'];
	}
}
