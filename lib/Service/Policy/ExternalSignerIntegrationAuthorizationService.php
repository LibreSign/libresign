<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\Policy;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\IdentifyMethod;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\ParticipantRole;
use OCA\Libresign\Service\IdentifyMethodService;
use OCA\Libresign\Service\Policy\Model\PolicySpec;
use OCA\Libresign\Service\Policy\Provider\ExternalSignerIntegration\ExternalSignerIntegrationPolicy;
use OCP\IUser;
use function in_array;

class ExternalSignerIntegrationAuthorizationService {
	public function __construct(
		private PolicyService $policyService,
	) {
	}

	/**
	 * Check whether the user is authorized by the external_signer_integration policy.
	 */
	public function isUserAuthorized(?IUser $user): bool {
		if (!$user instanceof IUser) {
			return false;
		}

		$resolved = $this->policyService->resolveForUser(ExternalSignerIntegrationPolicy::KEY, $user);

		return $resolved->getEffectiveValue() === true
			&& in_array($resolved->getSourceScope(), [PolicySpec::SCOPE_GROUP, 'user_policy'], true);
	}

	/**
	 * Check whether the user owns the signing request file.
	 */
	public function isRequesterOwner(?IUser $user, File $file): bool {
		if (!$user instanceof IUser) {
			return false;
		}

		if ($file->isDeletedAccount()) {
			return false;
		}

		$ownerUserId = $file->getUserId();

		return $ownerUserId !== '' && $ownerUserId === $user->getUID();
	}

	/**
	 * Check whether the sign request participant is an eligible external signer.
	 *
	 * @param array<IdentifyMethod> $identifyMethods
	 */
	public function isExternalSignerEligible(SignRequest $signRequest, array $identifyMethods): bool {
		if ($signRequest->getParticipantRoleEnum() !== ParticipantRole::SIGNER) {
			return false;
		}

		if ($identifyMethods === []) {
			return false;
		}

		foreach ($identifyMethods as $identifyMethod) {
			if (!$identifyMethod instanceof IdentifyMethod) {
				return false;
			}

			if ($identifyMethod->getIdentifierKey() === IdentifyMethodService::IDENTIFY_ACCOUNT) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Check whether the user may access external signer integration for a sign request.
	 *
	 * @param array<IdentifyMethod> $identifyMethods
	 */
	public function canAccessExternalSigner(?IUser $user, File $file, SignRequest $signRequest, array $identifyMethods): bool {
		$fileId = $file->getId();
		if ($fileId <= 0 || $signRequest->getFileId() !== $fileId) {
			return false;
		}

		return $this->isUserAuthorized($user)
			&& $this->isRequesterOwner($user, $file)
			&& $this->isExternalSignerEligible($signRequest, $identifyMethods);
	}
}
