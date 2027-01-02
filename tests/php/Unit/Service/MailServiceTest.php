<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Unit\Service;

use OCA\Libresign\Db\File;
use OCA\Libresign\Db\FileMapper;
use OCA\Libresign\Db\SignRequest;
use OCA\Libresign\Exception\LibresignException;
use OCA\Libresign\Exception\MailTransportException;
use OCA\Libresign\Service\IdDoc\IdDocRejectionEmailTemplateBuilder;
use OCA\Libresign\Service\MailService;
use OCA\Libresign\Service\Policy\Model\ResolvedPolicy;
use OCA\Libresign\Service\Policy\PolicyService;
use OCA\Libresign\Service\Policy\Provider\MailSenderStrategy\MailSenderStrategyPolicy;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage as ISystemMessage;
use OCP\Mail\Provider\Address;
use OCP\Mail\Provider\IManager as IMailProviderManager;
use OCP\Mail\Provider\IMessage;
use OCP\Mail\Provider\IMessageSend;
use OCP\Mail\Provider\IService;
use OCP\Mail\Provider\Message;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * @internal
 */
final class MailServiceTest extends \OCA\Libresign\Tests\Unit\TestCase {
	private LoggerInterface&MockObject $logger;
	private IMailer&MockObject $mailer;
	private FileMapper&MockObject $fileMapper;
	private IdDocRejectionEmailTemplateBuilder&MockObject $rejectionEmailTemplates;
	private IURLGenerator&MockObject $urlGenerator;
	private PolicyService&MockObject $policyService;
	private IMailProviderManager&MockObject $mailProviderManager;
	private IUserManager&MockObject $userManager;
	private MailService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->mailer = $this->createMock(IMailer::class);
		$this->fileMapper = $this->createMock(FileMapper::class);
		$l10n = $this->createMock(IL10N::class);
		$this->rejectionEmailTemplates = $this->createMock(IdDocRejectionEmailTemplateBuilder::class);
		$l10n
			->method('t')
			->willReturnArgument(0);
		$l10n
			->method('n')
			->willReturnCallback(static fn (string $singular, string $plural, int $count): string => $count === 1 ? $singular : $plural);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->policyService = $this->createMock(PolicyService::class);
		$this->mailProviderManager = $this->createMock(IMailProviderManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->service = new MailService(
			$this->logger,
			$this->mailer,
			$this->fileMapper,
			$l10n,
			$this->urlGenerator,
			$this->policyService,
			$this->mailProviderManager,
			$this->userManager,
			$this->rejectionEmailTemplates,
		);
	}

	#[DataProvider('rejectedEmailRecipients')]
	public function testRejectedIdEmailSendsComposedTemplate(bool $accountSigner, ?string $userId): void {
		$request = $this->mockSignRequest();
		$file = new File();
		$file->setName('Identity <private>.pdf');
		$reason = "The scan is incomplete.\nPlease upload a replacement.";
		$template = $this->createMock(IEMailTemplate::class);
		$this->rejectionEmailTemplates->expects($this->once())->method('build')
			->with($request, $file, $reason, $accountSigner, $userId)->willReturn($template);
		$message = $this->mockSystemMessage();
		$message->expects($this->once())->method('setTo')->with(['signer@example.test']);
		$message->expects($this->once())->method('useTemplate')->with($template);
		$this->mailer->expects($this->once())->method('send')->with($message)->willReturn([]);

		$this->service->notifyIdentificationDocumentRejected(
			$request, 'signer@example.test', $file, $reason, $accountSigner, $userId,
		);
	}

	public function testRejectedIdEmailTemplateFailureIsRetrySafeBeforeSubmission(): void {
		$error = new \RuntimeException('Template unavailable');
		$this->rejectionEmailTemplates->method('build')->willThrowException($error);
		$this->mailer->expects($this->never())->method('createMessage');
		$this->mailer->expects($this->never())->method('send');
		try {
			$this->service->notifyIdentificationDocumentRejected($this->mockSignRequest(), 'signer@example.test', new File(), 'Expired', true, 'signer');
			$this->fail('Template preparation failure must be propagated');
		} catch (\OCA\Libresign\Exception\NotificationPreparationException $exception) {
			$this->assertSame('id_doc_rejection_template_failed', $exception->reasonCode);
			$this->assertSame($error, $exception->getPrevious());
		}
	}

	public static function rejectedEmailRecipients(): array {
		return [
			'Nextcloud account' => [true, 'signer'],
			'external signer' => [false, null],
		];
	}

	public function testSuccessNotifyUnsignedUser():void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_SYSTEM);
		$this->mailer->expects($this->once())
			->method('send');
		$this->mailProviderManager->expects($this->never())
			->method('has');

		$actual = $this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
		$this->assertNull($actual);
	}

	public function testSuccessNotifyUnsignedObserverUsesValidationLink(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_SYSTEM);

		$emailTemplate = $this->createMock(IEMailTemplate::class);
		$emailTemplate->expects($this->once())
			->method('setSubject')
			->with('LibreSign: A document is ready to view')
			->willReturnSelf();
		$emailTemplate->expects($this->once())
			->method('addHeader')
			->willReturnSelf();
		$emailTemplate->expects($this->once())
			->method('addHeading')
			->with('Document to view', false)
			->willReturnSelf();
		$emailTemplate->expects($this->once())
			->method('addBodyText')
			->with('A document is ready to view. Open the link below:')
			->willReturnSelf();
		$emailTemplate->expects($this->once())
			->method('addBodyButton')
			->with('View "%s"', 'https://example.com/validation/file-uuid')
			->willReturnSelf();

		$this->mailer->expects($this->once())
			->method('createEMailTemplate')
			->willReturn($emailTemplate);
		$message = $this->mockSystemMessage();
		$message->expects($this->once())->method('setTo')->willReturnSelf();
		$message->expects($this->once())->method('useTemplate')->with($emailTemplate)->willReturnSelf();
		$this->mailer->expects($this->once())
			->method('send');

		$signRequest = new SignRequest();
		$signRequest->setUuid('observer-uuid');
		$signRequest->setFileId(1);
		$signRequest->setDisplayName('Jane Observer');
		$signRequest->setParticipantRole('observer');

		$this->urlGenerator
			->expects($this->once())
			->method('linkToRouteAbsolute')
			->with(
				'libresign.page.validationFilePublic',
				['uuid' => 'file-uuid'],
			)
			->willReturn('https://example.com/validation/file-uuid');

		$this->service->notifyUnsignedUser($signRequest, 'observer@example.com');
	}

	public function testFailToSendMailToUnsignedUser():void {
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Notify unsigned notification mail could not be sent');

		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_SYSTEM);
		$this->mailer
			->method('send')
			->willReturnCallback(function (): never {
				throw new \Exception('Error Processing Request', 1);
			});

		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testNotifySignDataUpdatedUsesSystemMailerByDefault(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_SYSTEM);
		$this->mailer->expects($this->once())
			->method('send');
		$this->mailProviderManager->expects($this->never())
			->method('has');

		$this->service->notifySignDataUpdated($this->mockSignRequest(), 'a@b.coop');
	}

	public function testNotifyUnsignedUserSendsThroughRequesterAccount(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mockEmailTemplate();
		$this->mockRequesterAccount('requester@domain.coop');
		$service = $this->mockSendableService(new Address('requester@domain.coop', 'Requester'));
		$this->mailProviderManager->method('has')->willReturn(true);
		$this->mailProviderManager->expects($this->once())
			->method('findServiceByAddress')
			->with('requester', 'requester@domain.coop')
			->willReturn($service);
		$sent = null;
		$service->expects($this->once())
			->method('sendMessage')
			->willReturnCallback(function (IMessage $message) use (&$sent): void {
				$sent = $message;
			});
		$this->mailer->expects($this->never())
			->method('send');

		$this->service->notifyUnsignedUser($this->mockSignRequest('John Doe'), 'a@b.coop');

		$this->assertInstanceOf(IMessage::class, $sent);
		$this->assertSame('requester@domain.coop', $sent->getFrom()?->getAddress());
		$this->assertSame('Requester', $sent->getFrom()?->getLabel());
		$this->assertCount(1, $sent->getTo());
		$this->assertSame('a@b.coop', $sent->getTo()[0]->getAddress());
		$this->assertSame('John Doe', $sent->getTo()[0]->getLabel());
		$this->assertSame('Rendered subject', $sent->getSubject());
		$this->assertSame('<p>Rendered html</p>', $sent->getBodyHtml());
		$this->assertSame('Rendered text', $sent->getBodyPlain());
	}

	public function testNotifySignDataUpdatedSendsThroughRequesterAccount(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mockEmailTemplate();
		$this->mockRequesterAccount('requester@domain.coop');
		$service = $this->mockSendableService(new Address('requester@domain.coop'));
		$this->mailProviderManager->method('has')->willReturn(true);
		$this->mailProviderManager->method('findServiceByAddress')->willReturn($service);
		$service->expects($this->once())
			->method('sendMessage');
		$this->mailer->expects($this->never())
			->method('send');

		$this->service->notifySignDataUpdated($this->mockSignRequest(), 'a@b.coop');
	}

	public function testRequesterStrategyOmitsRecipientLabelWithoutDisplayName(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mockEmailTemplate();
		$this->mockRequesterAccount('requester@domain.coop');
		$service = $this->mockSendableService(new Address('requester@domain.coop'));
		$this->mailProviderManager->method('has')->willReturn(true);
		$this->mailProviderManager->method('findServiceByAddress')->willReturn($service);
		$sent = null;
		$service->expects($this->once())
			->method('sendMessage')
			->willReturnCallback(function (IMessage $message) use (&$sent): void {
				$sent = $message;
			});

		$this->service->notifyUnsignedUser($this->mockSignRequest(''), 'a@b.coop');

		$this->assertInstanceOf(IMessage::class, $sent);
		$this->assertSame('a@b.coop', $sent->getTo()[0]->getAddress());
		$this->assertNull($sent->getTo()[0]->getLabel());
	}

	public function testRequesterStrategyFallsBackWhenNoProviderIsAvailable(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mailProviderManager->method('has')->willReturn(false);
		$this->mailProviderManager->expects($this->never())
			->method('findServiceByAddress');
		$this->logger->expects($this->once())
			->method('info');
		$this->mailer->expects($this->once())
			->method('send');

		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testRequesterStrategyFallsBackWhenRequesterIsUnknown(): void {
		$this->mockRequest(requesterId: '');
		$this->policyService->expects($this->once())
			->method('resolveForUserId')
			->with(MailSenderStrategyPolicy::KEY, null)
			->willReturn((new ResolvedPolicy())->setEffectiveValue(MailSenderStrategyPolicy::STRATEGY_REQUESTER));
		$this->mailProviderManager->expects($this->never())
			->method('has');
		$this->mailer->expects($this->once())
			->method('send');

		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testRequesterStrategyFallsBackWhenRequesterAccountIsMissing(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mailProviderManager->method('has')->willReturn(true);
		$this->userManager->method('get')->with('requester')->willReturn(null);
		$this->mailProviderManager->expects($this->never())
			->method('findServiceByAddress');
		$this->logger->expects($this->once())
			->method('info');
		$this->mailer->expects($this->once())
			->method('send');

		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testRequesterStrategyFallsBackWhenNoAccountMatchesTheRequesterAddress(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mockRequesterAccount('requester@domain.coop');
		$this->mailProviderManager->method('has')->willReturn(true);
		$this->mailProviderManager->expects($this->once())
			->method('findServiceByAddress')
			->with('requester', 'requester@domain.coop')
			->willReturn(null);
		$this->mailProviderManager->expects($this->never())
			->method('services');
		$this->logger->expects($this->once())
			->method('info');
		$this->mailer->expects($this->once())
			->method('send');

		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testRequesterStrategyFallsBackWhenTheMatchingAccountCannotSend(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mockRequesterAccount('requester@domain.coop');
		$this->mailProviderManager->method('has')->willReturn(true);
		$this->mailProviderManager->expects($this->once())
			->method('findServiceByAddress')
			->with('requester', 'requester@domain.coop')
			->willReturn($this->createStub(IService::class));
		$this->mailProviderManager->expects($this->never())
			->method('services');
		$this->logger->expects($this->once())
			->method('info');
		$this->mailer->expects($this->once())
			->method('send');

		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testRequesterStrategyFallsBackWhenTheRequesterHasNoEmailAddress(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mockRequesterAccount('');
		$this->mailProviderManager->method('has')->willReturn(true);
		$this->mailProviderManager->expects($this->never())
			->method('findServiceByAddress');
		$this->mailProviderManager->expects($this->never())
			->method('services');
		$this->logger->expects($this->once())
			->method('info');
		$this->mailer->expects($this->once())
			->method('send');

		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testRequesterTransportErrorNeverTriggersDuplicateFallback(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mockEmailTemplate();
		$this->mockRequesterAccount('requester@domain.coop');
		$service = $this->mockSendableService(new Address('requester@domain.coop'));
		$this->mailProviderManager->method('has')->willReturn(true);
		$this->mailProviderManager->method('findServiceByAddress')->willReturn($service);
		$service->method('sendMessage')->willThrowException(new \RuntimeException('Timeout after DATA'));
		$this->mailer->expects($this->never())->method('send');
		$this->expectException(LibresignException::class);
		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testSystemMailerReportsFailedRecipientList(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_SYSTEM);
		$this->mailer->method('send')->willReturn(['a@b.coop']);
		$this->expectException(LibresignException::class);
		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testCanceledNotificationLogsRejectedRecipient(): void {
		$this->mockRequest();
		$this->mailer->method('send')->willReturn(['a@b.coop']);
		$this->logger->expects($this->once())->method('error');
		$this->expectException(LibresignException::class);
		$this->service->notifyCanceledRequest($this->mockSignRequest(), 'a@b.coop', new File());
	}

	public function testRequesterStrategyFallbackSetsReplyToRequesterWhenNoProviderIsAvailable(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mockRequesterAccount('requester@domain.coop', 'Requester Name');
		$this->mailProviderManager->method('has')->willReturn(false);
		$systemMessage = $this->mockSystemMessage();
		$systemMessage->expects($this->once())
			->method('setReplyTo')
			->with(['requester@domain.coop' => 'Requester Name']);
		$this->mailer->expects($this->once())
			->method('send')
			->with($systemMessage);

		$this->service->notifySignDataUpdated($this->mockSignRequest(), 'a@b.coop');
	}

	public function testRequesterStrategyFallbackWithoutRequesterEmailDoesNotSetReplyTo(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mockRequesterAccount('');
		$this->mailProviderManager->method('has')->willReturn(true);
		$this->mailProviderManager->method('services')->willReturn([]);
		$systemMessage = $this->mockSystemMessage();
		$systemMessage->expects($this->never())
			->method('setReplyTo');
		$this->mailer->expects($this->once())
			->method('send');

		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testSystemStrategyDoesNotSetReplyTo(): void {
		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_SYSTEM);
		$this->mockRequesterAccount('requester@domain.coop');
		$systemMessage = $this->mockSystemMessage();
		$systemMessage->expects($this->never())
			->method('setReplyTo');
		$this->mailer->expects($this->once())
			->method('send');

		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testRequesterStrategyThrowsWhenFallbackAlsoFails(): void {
		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Notify unsigned notification mail could not be sent');

		$this->mockRequest();
		$this->mockStrategy(MailSenderStrategyPolicy::STRATEGY_REQUESTER);
		$this->mailProviderManager->method('has')->willReturn(false);
		$this->mailer->method('send')
			->willThrowException(new \Exception('Error Processing Request', 1));

		$this->service->notifyUnsignedUser($this->mockSignRequest(), 'a@b.coop');
	}

	public function testSendCodeToSignAcceptsSuccessfulSubmission(): void {
		$this->mockEmailTemplate();
		$message = $this->mockSystemMessage();
		$message->expects($this->once())
			->method('setTo')
			->with(['recipient@example.com']);
		$this->mailer->expects($this->once())
			->method('send')
			->with($message)
			->willReturn([]);

		$this->service->sendCodeToSign('recipient@example.com', '', '123456');
	}

	public function testSendCodeToSignReportsRejectedRecipients(): void {
		$this->mockEmailTemplate();
		$message = $this->mockSystemMessage();
		$this->mailer->expects($this->once())
			->method('send')
			->with($message)
			->willReturn(['recipient@example.com']);
		$this->logger->expects($this->once())->method('error');

		$this->expectException(LibresignException::class);
		$this->expectExceptionMessage('Mail with code to sign document could not be sent');
		$this->service->sendCodeToSign('recipient@example.com', 'Recipient', '123456');
	}

	public function testNotifySignedCopyDescribesWorkflowCompletionWithoutClaimingEveryoneSigned(): void {
		$emailTemplate = $this->createStub(IEMailTemplate::class);
		$capturedSubject = '';
		$capturedBodies = [];
		$emailTemplate->method('setSubject')
			->willReturnCallback(static function (string $subject) use (&$capturedSubject): void {
				$capturedSubject = $subject;
			});
		$emailTemplate->method('addBodyText')
			->willReturnCallback(static function (string $body) use (&$capturedBodies): void {
				$capturedBodies[] = $body;
			});
		$this->mailer->method('createEMailTemplate')->willReturn($emailTemplate);
		$this->mockSystemMessage();
		$this->mailer->method('send')->willReturn([]);

		$this->service->notifySignedCopy(
			$this->mockCompletedRequest(),
			'signer@example.com',
			'Signer',
			[['name' => 'a.pdf', 'url' => 'https://example.com/p/signed-copy/token-a']],
			30,
		);

		$this->assertSame('LibreSign: signing of "%s" is complete', $capturedSubject);
		$this->assertStringNotContainsStringIgnoringCase('everyone', $capturedSubject);
		$this->assertSame(
			'The signing workflow for "%s" is complete. You can open the signed document using the link below.',
			$capturedBodies[0] ?? '',
		);
		$this->assertStringNotContainsStringIgnoringCase('All signatures', $capturedBodies[0] ?? '');
	}

	public function testNotifySignedCopyLinksEachDocumentAndNeverAttaches(): void {
		$emailTemplate = $this->createStub(IEMailTemplate::class);
		$buttons = [];
		$emailTemplate->method('addBodyButton')
			->willReturnCallback(function (string $label, string $url) use (&$buttons): void {
				$buttons[] = [$label, $url];
			});
		$this->mailer->method('createEMailTemplate')->willReturn($emailTemplate);
		$this->mockRequesterAccount('requester@example.com');
		$message = $this->mockSystemMessage();
		$message->expects($this->once())
			->method('setTo')
			->with(['signer@example.com' => 'Signer']);
		$message->expects($this->once())
			->method('setReplyTo')
			->with(['requester@example.com' => 'Requester Name']);
		$message->expects($this->never())->method('attach');
		$this->mailer->expects($this->never())->method('createAttachment');
		$this->mailer->expects($this->once())->method('send')->with($message)->willReturn([]);

		$this->service->notifySignedCopy(
			$this->mockCompletedRequest(),
			'signer@example.com',
			'Signer',
			[
				['name' => 'a.pdf', 'url' => 'https://example.com/p/signed-copy/token-a'],
				['name' => 'b.pdf', 'url' => 'https://example.com/p/signed-copy/token-b'],
			],
			30,
		);

		$this->assertSame([
			['Open "%s"', 'https://example.com/p/signed-copy/token-a'],
			['Open "%s"', 'https://example.com/p/signed-copy/token-b'],
		], $buttons);
	}

	public function testNotifySignedCopyDoesNotUseThePublicValidationUrl(): void {
		$this->mockEmailTemplate();
		$this->mockSystemMessage();
		$this->urlGenerator->expects($this->never())->method('linkToRouteAbsolute');
		$this->mailer->method('send')->willReturn([]);

		$this->service->notifySignedCopy(
			$this->mockCompletedRequest(),
			'signer@example.com',
			'',
			[['name' => 'a.pdf', 'url' => 'https://example.com/p/signed-copy/token-a']],
			30,
		);
	}

	public function testNotifySignedCopyReportsRejectedRecipient(): void {
		$this->mockEmailTemplate();
		$this->mockSystemMessage();
		$this->mailer->method('send')->willReturn(['signer@example.com']);

		$this->expectException(MailTransportException::class);
		$this->service->notifySignedCopy(
			$this->mockCompletedRequest(),
			'signer@example.com',
			'',
			[['name' => 'a.pdf', 'url' => 'https://example.com/p/signed-copy/token-a']],
			30,
		);
	}

	private function mockCompletedRequest(): File {
		$file = new File();
		$file->setName('Contract');
		$file->setUuid('file-uuid');
		$file->setUserId('requester');
		return $file;
	}

	private function mockSignRequest(string $displayName = 'John Doe'): SignRequest {
		$signRequest = new SignRequest();
		$signRequest->setUuid('asdfg');
		$signRequest->setFileId(1);
		$signRequest->setDisplayName($displayName);
		$signRequest->setParticipantRole('signer');
		return $signRequest;
	}

	private function mockRequest(string $requesterId = 'requester'): void {
		$file = new File();
		$file->setName('Filename');
		$file->setUuid('file-uuid');
		$file->setUserId($requesterId);
		$this->fileMapper
			->method('getById')
			->with(1)
			->willReturn($file);
	}

	private function mockStrategy(string $strategy): void {
		$this->policyService
			->method('resolveForUserId')
			->with(MailSenderStrategyPolicy::KEY, 'requester')
			->willReturn((new ResolvedPolicy())->setEffectiveValue($strategy));
	}

	private function mockEmailTemplate(): void {
		$template = $this->createMock(IEMailTemplate::class);
		$template->method('renderSubject')->willReturn('Rendered subject');
		$template->method('renderHtml')->willReturn('<p>Rendered html</p>');
		$template->method('renderText')->willReturn('Rendered text');
		$this->mailer->method('createEMailTemplate')->willReturn($template);
	}

	private function mockRequesterAccount(string $email, string $displayName = 'Requester Name'): void {
		$user = $this->createMock(IUser::class);
		$user->method('getEMailAddress')->willReturn($email);
		$user->method('getDisplayName')->willReturn($displayName);
		$this->userManager->method('get')->with('requester')->willReturn($user);
	}

	private function mockSystemMessage(): ISystemMessage&MockObject {
		$message = $this->createMock(ISystemMessage::class);
		$this->mailer->method('createMessage')->willReturn($message);
		return $message;
	}

	/**
	 * @return IService&IMessageSend&MockObject
	 */
	private function mockSendableService(Address $primaryAddress): MockObject {
		$service = $this->createMockForIntersectionOfInterfaces([IService::class, IMessageSend::class]);
		$service->method('initiateMessage')->willReturnCallback(static fn (): Message => new Message());
		$service->method('getPrimaryAddress')->willReturn($primaryAddress);
		return $service;
	}
}
