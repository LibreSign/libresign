<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service\IdDoc;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\IdDocEvent;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;

/** Compose the emails of a submitted or approved identification document. */
class IdDocEventEmailTemplateBuilder {
	public function __construct(
		private IUserManager $users,
		private IFactory $l10nFactory,
		private IMailer $mailer,
		private IURLGenerator $urls,
	) {
	}

	public function build(
		IdDocEvent $event,
		SignRequest $signRequest,
		File $document,
		bool $accountRecipient,
		?string $recipientUserId = null,
	): IEMailTemplate {
		$l10n = $this->recipientL10n($recipientUserId);
		$template = $this->mailer->createEMailTemplate('libresign.' . $event->value);
		$template->setLanguage($l10n->getLanguageCode());
		match ($event) {
			IdDocEvent::Submitted => $this->addSubmitted($template, $l10n, $document->getName()),
			IdDocEvent::Approved => $this->addApproved($template, $l10n, $document->getName(), $accountRecipient ? null : $signRequest->getUuid()),
		};
		$template->addFooter();
		return $template;
	}

	// Resolve language at delivery time: a queued message has no request context.
	private function recipientL10n(?string $userId): IL10N {
		$recipient = $userId !== null ? $this->users->get($userId) : null;
		$language = $recipient instanceof IUser ? $this->l10nFactory->getUserLanguage($recipient) : null;
		return $this->l10nFactory->get('libresign', $language);
	}

	private function addSubmitted(IEMailTemplate $template, IL10N $l10n, string $name): void {
		// TRANSLATORS Subject of an email telling an approver that an identification document is waiting for review.
		$template->setSubject($l10n->t('LibreSign: Identification document waiting for approval'));
		$template->addHeader();
		// TRANSLATORS Email heading shown to an approver of identification documents.
		$template->addHeading($l10n->t('An identification document is waiting for your review'));
		// TRANSLATORS Email body shown to an approver. %s is the document filename.
		$template->addBodyText($l10n->t('The identification document "%s" was submitted for approval.', [$name]));
		$template->addBodyButton(
			// TRANSLATORS Email button that opens the list of identification documents waiting for approval.
			$l10n->t('Review identification documents'),
			$this->urls->linkToRouteAbsolute('libresign.page.indexFPath', ['path' => 'docs/id-docs/validation']),
		);
	}

	private function addApproved(IEMailTemplate $template, IL10N $l10n, string $name, ?string $guestUuid): void {
		// TRANSLATORS Subject of an email telling the signer that their identification document was approved.
		$template->setSubject($l10n->t('LibreSign: Identification document approved'));
		$template->addHeader();
		// TRANSLATORS Email heading shown to a signer whose identification document was approved.
		$template->addHeading($l10n->t('Your identification document was approved'));
		// TRANSLATORS Email body shown to the signer. %s is the document filename.
		$template->addBodyText($l10n->t('The identification document "%s" was approved. You can now continue signing.', [$name]));
		$template->addBodyButton(
			// TRANSLATORS Email button that returns the signer to the signing flow.
			$l10n->t('Continue signing'),
			$guestUuid === null
				? $this->urls->linkToRouteAbsolute('libresign.page.indexF')
				: $this->urls->linkToRouteAbsolute('libresign.page.signFPath', ['uuid' => $guestUuid, 'path' => 'pdf']),
		);
	}
}
