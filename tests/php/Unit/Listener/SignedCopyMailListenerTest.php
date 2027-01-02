<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Listener;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\NodeType;
use OCA\Libresign\Events\SigningRequestCompletedEvent;
use OCA\Libresign\Listener\SignedCopyMailListener;
use OCA\Libresign\Service\SignedCopyMailService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class SignedCopyMailListenerTest extends TestCase {
	private FileMapper&Stub $fileMapper;

	protected function setUp(): void {
		$this->fileMapper = $this->createStub(FileMapper::class);
	}

	public function testQueuesSignedCopyForCompletedRequest(): void {
		$file = $this->completedFile();
		$this->fileMapper->method('getByUuid')->willReturn($file);
		$signedCopyMailService = $this->createMock(SignedCopyMailService::class);
		$signedCopyMailService->expects($this->once())->method('queue')->with($file);
		$listener = new SignedCopyMailListener(
			$this->fileMapper,
			$signedCopyMailService,
			$this->createStub(LoggerInterface::class),
		);

		$listener->handle($this->completedEvent($file));
	}

	public function testIgnoresUnknownRequest(): void {
		$file = $this->completedFile();
		$this->fileMapper->method('getByUuid')->willThrowException(new DoesNotExistException('missing'));
		$signedCopyMailService = $this->createMock(SignedCopyMailService::class);
		$signedCopyMailService->expects($this->never())->method('queue');
		$listener = new SignedCopyMailListener(
			$this->fileMapper,
			$signedCopyMailService,
			$this->createStub(LoggerInterface::class),
		);

		$listener->handle($this->completedEvent($file));
	}

	public function testLogsAndDoesNotRethrowWhenQueueFails(): void {
		$file = $this->completedFile();
		$this->fileMapper->method('getByUuid')->willReturn($file);
		$failure = new \RuntimeException('outbox unavailable');
		$signedCopyMailService = $this->createMock(SignedCopyMailService::class);
		$signedCopyMailService->expects($this->once())->method('queue')->with($file)->willThrowException($failure);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('error')
			->with(
				$this->stringContains('signed copy'),
				$this->callback(static fn (array $context): bool => ($context['exception'] ?? null) === $failure),
			);
		$listener = new SignedCopyMailListener($this->fileMapper, $signedCopyMailService, $logger);

		$listener->handle($this->completedEvent($file));
	}

	public function testLogsAndDoesNotRethrowWhenFileLookupFails(): void {
		$file = $this->completedFile();
		$failure = new \RuntimeException('database unavailable');
		$this->fileMapper->method('getByUuid')->willThrowException($failure);
		$signedCopyMailService = $this->createMock(SignedCopyMailService::class);
		$signedCopyMailService->expects($this->never())->method('queue');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())
			->method('error')
			->with(
				'Failed to queue signed copy mail',
				$this->callback(static fn (array $context): bool => ($context['exception'] ?? null) === $failure),
			);
		$listener = new SignedCopyMailListener($this->fileMapper, $signedCopyMailService, $logger);

		$listener->handle($this->completedEvent($file));
	}

	private function completedFile(): File {
		$file = new File();
		$file->setId(7);
		$file->setUuid('request-uuid');
		$file->setStatus(FileStatus::SIGNED->value);
		$file->setNodeTypeEnum(NodeType::FILE);
		return $file;
	}

	private function completedEvent(File $file): SigningRequestCompletedEvent {
		$event = SigningRequestCompletedEvent::fromTransition($file, FileStatus::ABLE_TO_SIGN->value);
		$this->assertNotNull($event);
		return $event;
	}
}
