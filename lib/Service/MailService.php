<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Enum\NotificationDeliveryState;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Exception\MailTransportException;
use OCA\Libresign\Exception\NotificationPreparationException;
use OCA\Libresign\Service\IdDoc\IdDocRejectionEmailTemplateBuilder;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\MailSenderStrategy\MailSenderStrategyPolicy;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Mail\Provider\Address;
use OCP\Mail\Provider\IManager as IMailProviderManager;
use OCP\Mail\Provider\IMessageSend;
use OCP\Mail\Provider\IService;
use Psr\Log\LoggerInterface;

class MailService {
	/** @var array */
	private $files = [];

	public function __construct(
		private LoggerInterface $logger,
		private IMailer $mailer,
		private FileMapper $fileMapper,
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
		private IAppConfig $appConfig,
		private PolicyService $policyService,
		private IMailProviderManager $mailProviderManager,
		private IUserManager $userManager,
		private IdDocRejectionEmailTemplateBuilder $rejectionEmailTemplates,
	) {
	}

	/**
	 * @psalm-suppress MixedReturnStatement
	 */
	private function getFileById(int $fileId): File {
		if (!isset($this->files[$fileId])) {
			$this->files[$fileId] = $this->fileMapper->getById($fileId);
		}
		return $this->files[$fileId];
	}

	/**
	 * @psalm-suppress MixedMethodCall
	 */
	public function notifySignDataUpdated(SignRequest $data, string $email, ?string $description = null): void {
		$file = $this->getFileById($data->getFileId());
		$isObserver = $data->isObserver();

		$emailTemplate = $this->mailer->createEMailTemplate('settings.TestEmail');
		$this->applyParticipantNotificationHeader(
			$emailTemplate,
			$isObserver,
			// TRANSLATORS Email subject notifying an observer that a document changed and should be reviewed again.
			$this->l10n->t('LibreSign: Changes were made to a document'),
			// TRANSLATORS Email subject notifying a signer that a pending signature request changed and should be reviewed again.
			$this->l10n->t('LibreSign: Changes were made to a document waiting for your signature'),
		);

		if (!empty($description)) {
			$emailTemplate->addBodyText($description);
			$emailTemplate->addBodyText('');
		}

		$this->applyParticipantNotificationAction(
			$emailTemplate,
			$data,
			$file,
			$isObserver,
			// TRANSLATORS Email body telling an observer to reopen the document because some request details changed.
			$this->l10n->t('Changes were made to a document. Open the link below:'),
			// TRANSLATORS Email body telling the signer to reopen the request because some request details changed.
			$this->l10n->t('Changes were made to a document you need to sign. Open the link below:'),
		);
		try {
			$this->sendSignRequestNotification($emailTemplate, $data, $email);
		} catch (\Exception $e) {
			$this->logger->error('Notify changes in unsigned notification mail could not be sent');
			throw new LibresignException('Notify unsigned notification mail could not be sent', 1, $e);
		}
	}

	/**
	 * @psalm-suppress MixedMethodCall
	 */
	public function notifyUnsignedUser(SignRequest $data, string $email, ?string $description = null): void {
		$file = $this->getFileById($data->getFileId());
		$isObserver = $data->isObserver();

		$emailTemplate = $this->mailer->createEMailTemplate('settings.TestEmail');
		$this->applyParticipantNotificationHeader(
			$emailTemplate,
			$isObserver,
			// TRANSLATORS Email subject notifying an observer that a document is available to view.
			$this->l10n->t('LibreSign: A document is ready to view'),
			// TRANSLATORS Email subject notifying a signer that a document is ready for their digital signature.
			$this->l10n->t('LibreSign: A document is ready for your signature'),
		);

		if (!empty($description)) {
			$emailTemplate->addBodyText($description);
			$emailTemplate->addBodyText('');
		}

		$this->applyParticipantNotificationAction(
			$emailTemplate,
			$data,
			$file,
			$isObserver,
			// TRANSLATORS Email body inviting an observer to open the document and view it.
			$this->l10n->t('A document is ready to view. Open the link below:'),
			// TRANSLATORS Email body inviting the signer to open the document and sign it.
			$this->l10n->t('A document is ready for your signature. Open the link below:'),
		);
		try {
			$this->sendSignRequestNotification($emailTemplate, $data, $email);
		} catch (\Exception $e) {
			$this->logger->error('Notify unsigned notification mail could not be sent');
			throw new LibresignException('Notify unsigned notification mail could not be sent', 1, $e);
		}
	}

	private function applyParticipantNotificationHeader(
		IEMailTemplate $emailTemplate,
		bool $isObserver,
		string $observerSubject,
		string $signerSubject,
	): void {
		$emailTemplate->setSubject($isObserver ? $observerSubject : $signerSubject);
		$emailTemplate->addHeader();
		$emailTemplate->addHeading(
			$isObserver
				// TRANSLATORS Email heading shown above a document available for viewing.
				? $this->l10n->t('Document to view')
				// TRANSLATORS Email heading shown above a document awaiting the recipient's signature.
				: $this->l10n->t('Document to sign'),
			false,
		);
	}

	private function applyParticipantNotificationAction(
		IEMailTemplate $emailTemplate,
		SignRequest $data,
		File $file,
		bool $isObserver,
		string $observerBody,
		string $signerBody,
	): void {
		$emailTemplate->addBodyText($isObserver ? $observerBody : $signerBody);
		if ($isObserver) {
			$emailTemplate->addBodyButton(
				// TRANSLATORS Email button label that opens the document validation view. %s is the document filename.
				$this->l10n->t('View "%s"', [$file->getName()]),
				$this->buildValidationLink($file),
			);
			return;
		}

		$emailTemplate->addBodyButton(
			// TRANSLATORS Email button label that opens the signing page. %s is the document filename.
			$this->l10n->t('Sign "%s"', [$file->getName()]),
			$this->urlGenerator->linkToRouteAbsolute('libresign.page.sign', ['uuid' => $data->getUuid()]),
		);
	}

	/**
	 * Sends a signature request notification using the strategy configured in
	 * the mail_sender_strategy policy, falling back to the system mailer when
	 * the requester mail account cannot be used.
	 */
	private function sendSignRequestNotification(IEMailTemplate $emailTemplate, SignRequest $data, string $email): void {
		$requesterId = $this->getFileById($data->getFileId())->getUserId();
		if ($this->resolveMailSenderStrategy($requesterId) !== MailSenderStrategyPolicy::STRATEGY_REQUESTER) {
			$this->sendAsSystem($emailTemplate, $data, $email);
			return;
		}

		$requester = $requesterId !== '' ? $this->userManager->get($requesterId) : null;
		if ($this->sendAsRequester($emailTemplate, $data, $email, $requesterId, $requester)) {
			return;
		}
		// Keep replies going to the person who requested the signature even
		// when the message could not leave their own mail account.
		$this->sendAsSystem($emailTemplate, $data, $email, $this->replyToAddress($requester));
	}

	/**
	 * @return array<string, string>|null
	 */
	private function replyToAddress(?IUser $requester): ?array {
		if (!$requester instanceof IUser) {
			return null;
		}
		$address = (string)$requester->getEMailAddress();
		if ($address === '') {
			return null;
		}
		return [$address => $requester->getDisplayName()];
	}

	private function resolveMailSenderStrategy(string $requesterId): string {
		return (string)$this->policyService
			->resolveForUserId(MailSenderStrategyPolicy::KEY, $requesterId !== '' ? $requesterId : null)
			->getEffectiveValue();
	}

	/**
	 * @param array<string, string>|null $replyTo
	 */
	private function sendAsSystem(IEMailTemplate $emailTemplate, SignRequest $data, string $email, ?array $replyTo = null): void {
		$message = $this->mailer->createMessage();
		if ($data->getDisplayName()) {
			$message->setTo([$email => $data->getDisplayName()]);
		} else {
			$message->setTo([$email]);
		}
		if ($replyTo !== null) {
			$message->setReplyTo($replyTo);
		}
		$message->useTemplate($emailTemplate);
		$this->sendAndCheck($message);
	}

	/**
	 * An empty failure list means transport acceptance, not inbox delivery.
	 * Any returned recipient failure must not be reported as success.
	 */
	private function sendAndCheck(IMessage $message): void {
		try {
			$failed = $this->mailer->send($message);
		} catch (\Exception $e) {
			// A timeout can happen after SMTP DATA was accepted.
			throw new MailTransportException(
				'Mail transport returned no reliable submission result',
				NotificationDeliveryState::UNKNOWN,
				'smtp_outcome_unknown',
				$e,
			);
		}
		if ($failed !== []) {
			throw new MailTransportException(
				'Mail transport reported rejected recipients',
				NotificationDeliveryState::FAILED,
				'recipient_rejected_unclassified',
			);
		}
	}
	/**
	 * @return bool true when the message was sent through the requester mail account
	 */
	private function sendAsRequester(IEMailTemplate $emailTemplate, SignRequest $data, string $email, string $requesterId, ?IUser $requester): bool {
		// A missing or unusable account is safe to fall back from. A send
		// exception is not: it might occur *after* the SMTP server accepted.
		try {
			$service = $this->findRequesterMailService($requesterId, $requester);
		} catch (\Exception) {
			// Account lookup has no transport side effect.
			$this->logger->warning('Requester mail account lookup failed; using the system mailer');
			return false;
		}
		if ($service === null) {
			return false;
		}
		try {
			$message = $service->initiateMessage()
				->setFrom($service->getPrimaryAddress())
				->setTo(new Address($email, $data->getDisplayName() ?: null))
				->setSubject($emailTemplate->renderSubject())
				->setBodyHtml($emailTemplate->renderHtml())
				->setBodyPlain($emailTemplate->renderText());
		} catch (\Exception $e) {
			$this->logger->warning('Requester mail could not be prepared; using the system mailer');
			return false;
		}
		try {
			$service->sendMessage($message);
		} catch (\Exception $e) {
			throw new MailTransportException(
				'Requester mail submission outcome is unknown',
				NotificationDeliveryState::UNKNOWN,
				'requester_outcome_unknown',
				$e,
			);
		}
		return true;
	}

	private function findRequesterMailService(string $requesterId, ?IUser $requester): (IService&IMessageSend)|null {
		if ($requesterId === '' || !$this->mailProviderManager->has()) {
			$this->logger->info('No mail provider is available to send the notification as the requester, falling back to the system mailer.', [
				'requester' => $requesterId,
			]);
			return null;
		}
		if (!$requester instanceof IUser) {
			$this->logger->info('Requester account not found, falling back to the system mailer.', [
				'requester' => $requesterId,
			]);
			return null;
		}
		$address = (string)$requester->getEMailAddress();
		$service = $address !== '' ? $this->mailProviderManager->findServiceByAddress($requesterId, $address) : null;
		if ($service instanceof IMessageSend) {
			return $service;
		}
		$this->logger->info('No mail account matching the requester email address can send messages, falling back to the system mailer.', [
			'requester' => $requesterId,
		]);
		return null;
	}

	public function notifySignedUser(SignRequest $signRequest, string $email, File $libreSignFile, string $displayName): void {
		$emailTemplate = $this->mailer->createEMailTemplate('settings.TestEmail');
		// TRANSLATORS Email subject sent to the requester after another signer successfully signs the document.
		$emailTemplate->setSubject($this->l10n->t('LibreSign: A document has been signed'));
		$emailTemplate->addHeader();
		// TRANSLATORS Email heading shown after a document was completed by one signer.
		$emailTemplate->addHeading($this->l10n->t('Signed document'), false);
		// TRANSLATORS Email body confirming that a signer finished signing. %s is the display name of the signer who completed the document.
		$emailTemplate->addBodyText($this->l10n->t('%s signed the document. You can access it using the link below:', [$signRequest->getDisplayName()]));
		$link = $this->urlGenerator->linkToRouteAbsolute('libresign.page.indexFPath', [
			'path' => 'validation/' . $libreSignFile->getUuid(),
		]);
		$file = $this->getFileById($signRequest->getFileId());
		$emailTemplate->addBodyButton(
			// TRANSLATORS Email button label that opens the validation view of the signed document. %s is the document filename.
			$this->l10n->t('View signed document "%s"', [$file->getName()]),
			$link
		);
		$message = $this->mailer->createMessage();
		$message->setTo([$email => $displayName]);

		$message->useTemplate($emailTemplate);
		try {
			$this->sendAndCheck($message);
		} catch (\Exception $e) {
			$this->logger->error('Notify signed notification mail could not be sent');
			throw new LibresignException('Notify signed notification mail could not be sent', 1, $e);
		}
	}

	public function notifyIdentificationDocumentRejected(
		SignRequest $signRequest,
		string $email,
		File $document,
		string $reason,
		bool $accountSigner,
		?string $recipientUserId = null,
	): void {
		try {
			$template = $this->rejectionEmailTemplates->build(
				$signRequest,
				$document,
				$reason,
				$accountSigner,
				$recipientUserId,
			);
		} catch (\Exception $e) {
			throw new NotificationPreparationException('id_doc_rejection_template_failed', $e);
		}
		$message = $this->mailer->createMessage();
		$message->setTo([$email]);
		$message->useTemplate($template);
		$this->sendAndCheck($message);
	}

	/**
	 * Tells a recipient that every signature is complete and links to the
	 * signed documents. The mail never carries document content: each link
	 * is recipient-specific, expires and can be revoked.
	 *
	 * @param list<array{name: string, url: string}> $links
	 */
	public function notifySignedCopy(File $request, string $email, string $displayName, array $links, int $validityDays): void {
		$emailTemplate = $this->mailer->createEMailTemplate('settings.TestEmail');
		// TRANSLATORS Email subject sent after every participant signed. %s is the document or envelope name.
		$emailTemplate->setSubject($this->l10n->t('LibreSign: "%s" has been signed by everyone', [$request->getName()]));
		$emailTemplate->addHeader();
		// TRANSLATORS Email heading shown when every participant signed the document.
		$emailTemplate->addHeading($this->l10n->t('Signed document'), false);
		$emailTemplate->addBodyText($this->l10n->n(
			// TRANSLATORS Email body sent when every participant signed. %s is the document or envelope name. The signed document is available through the link below.
			'All signatures on "%s" are complete. You can open the signed document using the link below.',
			'All signatures on "%s" are complete. You can open the signed documents using the links below.',
			count($links),
			[$request->getName()],
		));
		foreach ($links as $link) {
			$emailTemplate->addBodyButton(
				// TRANSLATORS Email button label that opens a signed document. %s is the document filename.
				$this->l10n->t('Open "%s"', [$link['name']]),
				$link['url'],
			);
		}
		$emailTemplate->addBodyText($this->l10n->n(
			// TRANSLATORS Email note below the links. %n is the number of days the link stays valid.
			'The link is personal and stays valid for %n day.',
			'The link is personal and stays valid for %n days.',
			$validityDays,
		));
		$message = $this->mailer->createMessage();
		$message->setTo($displayName !== '' ? [$email => $displayName] : [$email]);
		$replyTo = $this->replyToAddress($this->userManager->get($request->getUserId()));
		if ($replyTo !== null) {
			$message->setReplyTo($replyTo);
		}
		$message->useTemplate($emailTemplate);
		$this->sendAndCheck($message);
	}

	public function notifyCanceledRequest(SignRequest $signRequest, string $email, File $libreSignFile): void {
		$emailTemplate = $this->mailer->createEMailTemplate('settings.TestEmail');
		// TRANSLATORS Email subject shown when the requester cancels a pending signature request.
		$emailTemplate->setSubject($this->l10n->t('LibreSign: A signature request has been canceled'));
		$emailTemplate->addHeader();
		// TRANSLATORS Email heading shown when a signature request is no longer active.
		$emailTemplate->addHeading($this->l10n->t('Signature request canceled'), false);
		// TRANSLATORS Email body text shown after cancellation. %s is the document filename that no longer needs a signature.
		$emailTemplate->addBodyText($this->l10n->t('The request for you to sign "%s" has been canceled.', [$libreSignFile->getName()]));
		$message = $this->mailer->createMessage();
		if ($signRequest->getDisplayName()) {
			$message->setTo([$email => $signRequest->getDisplayName()]);
		} else {
			$message->setTo([$email]);
		}
		$message->useTemplate($emailTemplate);
		try {
			$this->sendAndCheck($message);
		} catch (\Exception $e) {
			$this->logger->error('Notify canceled request mail could not be sent');
			throw new LibresignException('Notify canceled request mail could not be sent', 1, $e);
		}
	}

	private function buildValidationLink(File $file): string {
		return $this->urlGenerator->linkToRouteAbsolute('libresign.page.validationFilePublic', [
			'uuid' => $file->getUuid(),
		]);
	}

	public function sendCodeToSign(string $email, string $name, string $code): void {
		$emailTemplate = $this->mailer->createEMailTemplate('settings.TestEmail');
		// TRANSLATORS Email subject for a one-time verification code required to sign a document.
		$emailTemplate->setSubject($this->l10n->t('LibreSign: Verification code to sign a document'));
		$emailTemplate->addHeader();
		// TRANSLATORS Email instruction introducing the one-time code used to complete a digital signature.
		$emailTemplate->addBodyText($this->l10n->t('Use this code to sign the document:'));
		$emailTemplate->addBodyText($code);
		$message = $this->mailer->createMessage();
		if (!empty($name)) {
			$message->setTo([$email => $name]);
		} else {
			$message->setTo([$email]);
		}
		$message->useTemplate($emailTemplate);
		try {
			$this->sendAndCheck($message);
		} catch (\Exception $e) {
			$this->logger->error('Mail with code to sign document could not be sent: ' . $e->getMessage());
			throw new LibresignException('Mail with code to sign document could not be sent', 1);
		}
	}
}
