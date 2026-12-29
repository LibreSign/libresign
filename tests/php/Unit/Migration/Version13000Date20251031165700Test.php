<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Migration;

use OC\DB\Exceptions\DbalException;
use OCA\Libresign\Handler\CertificateEngine\CertificateEngineFactory;
use OCA\Libresign\Migration\Version13000Date20251031165700;
use OCA\Libresign\Service\CaIdentifierService;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\IAppData;
use OCP\Files\NotPermittedException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

final class Version13000Date20251031165700Test extends \OCA\Libresign\Tests\Unit\TestCase {
	/**
	 * @param class-string<\Exception>|null $deleteFailure
	 */
	#[DataProvider('provideBackupDeletion')]
	public function testDatabaseFailureToDeleteTheBackupIsNotReportedAsRestoreError(?string $deleteFailure, int $expectedErrors): void {
		$backup = fopen('php://memory', 'r+');
		fputcsv($backup, ['id', 'serial_number'], escape: '\\');
		rewind($backup);
		$file = $this->createMock(ISimpleFile::class);
		$file->method('read')->willReturn($backup);
		$delete = $file->expects($this->once())->method('delete');
		if ($deleteFailure !== null) {
			$delete->willThrowException($this->createStub($deleteFailure));
		}
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('fileExists')->willReturn(true);
		$folder->method('getFile')->willReturn($file);
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturn($folder);
		$appDataFactory = $this->createMock(IAppDataFactory::class);
		$appDataFactory->method('get')->willReturn($appData);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly($expectedErrors))->method('error');

		self::invokePrivate(new Version13000Date20251031165700(
			$this->createStub(IConfig::class),
			$this->createStub(IAppConfig::class),
			$this->createStub(CertificateEngineFactory::class),
			$this->createStub(CaIdentifierService::class),
			$this->createStub(IDBConnection::class),
			$appDataFactory,
			$logger,
		), 'restoreCrlDataFromDisk');
	}

	public static function provideBackupDeletion(): array {
		return [
			'deleted' => [null, 0],
			'database failure while deleting' => [DbalException::class, 0],
			'no permission to delete' => [NotPermittedException::class, 1],
		];
	}
}
