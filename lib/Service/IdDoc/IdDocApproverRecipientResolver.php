<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdDoc;

use OCA\Libresign\Service\Policy\Provider\ApprovalGroups\ApprovalGroupsPolicyValue;
use OCP\IGroupManager;

/** Resolve who is told that an identification document is waiting for approval. */
class IdDocApproverRecipientResolver {
	public function __construct(
		private IdDocsPolicyService $policy,
		private IGroupManager $groups,
	) {
	}

	/**
	 * Members of the approval groups, once each, without the uploader.
	 *
	 * @return list<array{uid: string, email: ?string}>
	 */
	public function resolve(?string $uploaderUserId = null): array {
		$recipients = [];
		foreach ($this->approvalGroupIds() as $groupId) {
			$group = $this->groups->get($groupId);
			if ($group === null) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				$uid = $user->getUID();
				if ($uid === $uploaderUserId || isset($recipients[$uid]) || !$user->isEnabled()) {
					continue;
				}
				$recipients[$uid] = ['uid' => $uid, 'email' => $user->getEMailAddress()];
			}
		}

		return array_values($recipients);
	}

	/** @return list<string> */
	private function approvalGroupIds(): array {
		return $this->policy->getApprovalGroups() ?: ApprovalGroupsPolicyValue::DEFAULT_GROUPS;
	}
}
