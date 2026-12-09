<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdentifyMethodMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Db\SignRequestMapper;
use OCA\Libresign\Enum\FileStatus;
use OCA\Libresign\Service\FolderService;
use OCP\IUser;
use OCP\Security\IHasher;
use OCP\Server;

trait SignRequestFixtures {
	private ?string $requestOwnerId = null;

	private function enableExternalSigningIdentification(): void {
		$this->getMockAppConfig()->setValueArray(Application::APP_ID, 'identify_methods', [
			['name' => 'email', 'enabled' => true, 'requirement' => 'required', 'signatureMethods' => [
				'emailToken' => ['enabled' => true],
				'clickToSign' => ['enabled' => true],
			]],
			['name' => 'account', 'enabled' => true, 'requirement' => 'required', 'signatureMethods' => [
				'clickToSign' => ['enabled' => true],
				'password' => ['enabled' => true],
			]],
		]);
		$this->getMockAppConfig()->setValueBool(Application::APP_ID, 'experimental_features', true);
	}

	private function account(string $userId): IUser {
		return $this->createAccount($userId, 'password');
	}

	private function accountSignRequest(string $userId): SignRequest {
		$signRequest = $this->signRequestFor(['method' => 'account', 'value' => $userId, 'mandatory' => 1], 'account ' . $userId);
		$identifyMethods = Server::get(IdentifyMethodMapper::class);
		$entities = $identifyMethods->getIdentifyMethodsFromSignRequestId($signRequest->getId());
		self::assertCount(1, $entities);
		$entities[0]->setIdentifiedAtDate(new \DateTime());
		$identifyMethods->update($entities[0]);
		return $signRequest;
	}

	private function emailSignRequest(string $email, ?string $signingCode, bool $identified = true): SignRequest {
		$signRequest = $this->signRequestFor(['method' => 'email', 'value' => $email, 'mandatory' => 1], 'email ' . $email);
		if ($signingCode !== null) {
			$identifyMethods = Server::get(IdentifyMethodMapper::class);
			$entities = $identifyMethods->getIdentifyMethodsFromSignRequestId($signRequest->getId());
			self::assertCount(1, $entities);
			$entities[0]->setCode(Server::get(IHasher::class)->hash($signingCode));
			if ($identified) {
				$entities[0]->setIdentifiedAtDate(new \DateTime());
			}
			$identifyMethods->update($entities[0]);
		}
		return $signRequest;
	}

	/** @param array{method: string, value: string, mandatory: int} $identifyMethod */
	private function signRequestFor(array $identifyMethod, string $name): SignRequest {
		$this->requestOwnerId ??= 'external-signing-owner-' . bin2hex(random_bytes(4));
		$owner = $this->account($this->requestOwnerId);
		$folders = Server::get(FolderService::class);
		$previousFolderUser = $folders->getUserId();
		$folders->setUserId($owner->getUID());
		try {
			$file = $this->requestSignFile([
				'file' => ['base64' => base64_encode((string)file_get_contents(__DIR__ . '/../../../../fixtures/pdfs/small_valid.pdf'))],
				'name' => 'external signing ' . $name,
				'status' => FileStatus::ABLE_TO_SIGN->value,
				'signers' => [['identifyMethods' => [$identifyMethod]]],
				'userManager' => $owner,
			]);
		} finally {
			$folders->setUserId($previousFolderUser);
		}
		self::assertInstanceOf(File::class, $file);
		$signRequests = Server::get(SignRequestMapper::class)->getByFileId($file->getId());
		self::assertCount(1, $signRequests);
		return $signRequests[0];
	}
}
