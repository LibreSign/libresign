<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Enum\SignRequestStatus;
use OCA\Libresign\Service\ReminderService;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Sabre\DAV\UUIDUtil;

#[Group('DB')]
final class ReminderServiceDbTest extends \OCA\Libresign\Tests\Unit\TestCase {
	/**
	 * Reminders say "you have a document to sign". Only people who can sign
	 * the document now may receive them.
	 */
	public function testRemindersOnlyGoToSignersWhoCanSignNow(): void {
		$file = $this->insertFile();
		$signRequests = [
			$this->insertSigner($file, 'can sign now', SignRequestStatus::ABLE_TO_SIGN),
			$this->insertSigner($file, 'waiting for their turn', SignRequestStatus::DRAFT),
			$this->insertSigner($file, 'rejected', SignRequestStatus::REJECTED),
			$this->insertSigner($file, 'signed', SignRequestStatus::SIGNED),
		];

		$reminderService = Server::get(ReminderService::class);
		$reminderService->save(daysBefore: 1, daysBetween: 1, max: 5, sendTimer: '10:00');
		try {
			$reminderService->sendReminders();
		} finally {
			$reminderService->save(daysBefore: 0, daysBetween: 0, max: 0, sendTimer: '');
		}

		$reminded = [];
		foreach ($signRequests as $signRequest) {
			$metadata = Server::get(SignRequestMapper::class)->getById($signRequest->getId())->getMetadata();
			if (count($metadata['notify']) > 1) {
				$reminded[] = $signRequest->getDisplayName();
			}
		}
		$this->assertSame(['can sign now'], $reminded);
	}

	private function insertFile(): File {
		$file = new File();
		$file->setNodeId(random_int(100000, 999999999));
		$file->setUserId('owner');
		$file->setUuid(UUIDUtil::getUUID());
		$file->setCreatedAt(new \DateTime('2026-01-01', new \DateTimeZone('UTC')));
		$file->setName('contract.pdf');
		$file->setStatus(FileStatus::ABLE_TO_SIGN->value);
		return Server::get(FileMapper::class)->insert($file);
	}

	private function insertSigner(File $file, string $name, SignRequestStatus $status): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setUuid(UUIDUtil::getUUID());
		$signRequest->setFileId($file->getId());
		$signRequest->setDisplayName($name);
		$signRequest->setStatusEnum($status);
		$signRequest->setCreatedAt(new \DateTime('2026-01-01', new \DateTimeZone('UTC')));
		$signRequest->setMetadata(['notify' => [['method' => 'mail', 'date' => strtotime('-2 days')]]]);
		if ($status === SignRequestStatus::SIGNED) {
			$signRequest->setSigned(new \DateTime('2026-01-02', new \DateTimeZone('UTC')));
		}
		$signRequest = Server::get(SignRequestMapper::class)->insert($signRequest);

		$method = new IdentifyMethod();
		$method->setSignRequestId($signRequest->getId());
		$method->setIdentifierKey('email');
		$method->setIdentifierValue(str_replace(' ', '-', $name) . '@example.test');
		$method->setMandatory(1);
		Server::get(IdentifyMethodMapper::class)->insert($method);
		return $signRequest;
	}
}
