<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\AppInfo;

use OCA\Files\Event\LoadSidebar;
use OCA\Libresign\Activity\Listener as ActivityListener;
use OCA\Libresign\Capabilities;
use OCA\Libresign\Dashboard\PendingSignaturesWidget;
use OCA\Libresign\Events\SendSignNotificationEvent;
use OCA\Libresign\Events\SignatureRejectedEvent;
use OCA\Libresign\Events\SignedEvent;
use OCA\Libresign\Events\SignRequestCanceledEvent;
use OCA\Libresign\Files\TemplateLoader;
use OCA\Libresign\Listener\BeforeNodeDeletedListener;
use OCA\Libresign\Listener\LoadAdditionalListener;
use OCA\Libresign\Listener\MailNotifyListener;
use OCA\Libresign\Listener\NotificationListener;
use OCA\Libresign\Listener\RevokeClickToSignCertificateListener;
use OCA\Libresign\Listener\TwofactorGatewayListener;
use OCA\Libresign\Listener\UserDeletedListener;
use OCA\Libresign\Middleware\GlobalInjectionMiddleware;
use OCA\Libresign\Middleware\InjectionMiddleware;
use OCA\Libresign\Notification\Notifier;
use OCA\Libresign\Search\FileSearchProvider;
use OCA\Libresign\Service\Notification\NotificationEventRouter;
use OCA\Libresign\Service\Notification\NotificationModuleCatalog;
use OCA\Libresign\Service\Signing\External\PublicationCommitter;
use OCA\Libresign\Service\Signing\External\PublicationEvents;
use OCA\Libresign\Service\Signing\External\PublicationNotifications;
use OCA\Libresign\Service\Signing\External\PublicationPreparation;
use OCA\Libresign\Service\Signing\External\PublicationPreparer;
use OCA\Libresign\Service\Signing\External\PublicationTransaction;
use OCA\Libresign\Service\Signing\Provider\RemoteSigningProviders;
use OCA\Libresign\Service\Signing\Provider\UnsupportedRemoteSigningProviders;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Cache\CacheEntryRemovedEvent;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\User\Events\UserDeletedEvent;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * @codeCoverageIgnore
 */
class Application extends App implements IBootstrap {
	public const APP_ID = 'libresign';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerMiddleWare(GlobalInjectionMiddleware::class, true);
		$context->registerMiddleWare(InjectionMiddleware::class);
		$context->registerCapability(Capabilities::class);

		$context->registerNotifierService(Notifier::class);

		$context->registerSearchProvider(FileSearchProvider::class);
		$context->registerEventListener(LoadSidebar::class, TemplateLoader::class);
		$context->registerEventListener(BeforeNodeDeletedEvent::class, BeforeNodeDeletedListener::class);
		$context->registerEventListener(CacheEntryRemovedEvent::class, BeforeNodeDeletedListener::class);

		// Files newFile listener
		$context->registerEventListener('OCA\\Files\\Event\\LoadAdditionalScriptsEvent', LoadAdditionalListener::class);

		// Activity listeners
		$context->registerEventListener(SendSignNotificationEvent::class, ActivityListener::class);
		$context->registerEventListener(SignedEvent::class, ActivityListener::class);
		$context->registerEventListener(SignRequestCanceledEvent::class, ActivityListener::class);
		$context->registerEventListener(SignatureRejectedEvent::class, ActivityListener::class);

		// One dispatcher isolates channel failures. New delivery channels
		// register one handler here without changing existing channels.
		// Each module declares the business events that it supports.
		// Add one module here; do not edit existing channels or the router.
		$context->registerServiceAlias(PublicationPreparation::class, PublicationPreparer::class);
		$context->registerServiceAlias(PublicationTransaction::class, PublicationCommitter::class);
		$context->registerServiceAlias(PublicationNotifications::class, PublicationEvents::class);
		$context->registerServiceAlias(RemoteSigningProviders::class, UnsupportedRemoteSigningProviders::class);
		$context->registerService(NotificationModuleCatalog::class, static fn (ContainerInterface $container): NotificationModuleCatalog => new NotificationModuleCatalog([
			$container->get(NotificationListener::class),
			$container->get(MailNotifyListener::class),
			$container->get(TwofactorGatewayListener::class),
		]));
		$context->registerService(NotificationEventRouter::class, static fn (ContainerInterface $container): NotificationEventRouter => NotificationEventRouter::fromModules(
			$container->get(NotificationModuleCatalog::class)->all(),
			$container->get(LoggerInterface::class),
			$container->get(\OCP\IDBConnection::class),
		));
		// Certificate revocation is part of the signing lifecycle. Do not
		// postpone it until external transports have returned.
		$context->registerEventListener(SignedEvent::class, RevokeClickToSignCertificateListener::class);

		$context->registerEventListener(SendSignNotificationEvent::class, NotificationEventRouter::class);
		$context->registerEventListener(SignedEvent::class, NotificationEventRouter::class);
		$context->registerEventListener(SignRequestCanceledEvent::class, NotificationEventRouter::class);

		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);

		$context->registerDashboardWidget(PendingSignaturesWidget::class);

		$context->registerSetupCheck(\OCA\Libresign\SetupCheck\JavaSetupCheck::class);
		$context->registerSetupCheck(\OCA\Libresign\SetupCheck\JSignPdfSetupCheck::class);
		$context->registerSetupCheck(\OCA\Libresign\SetupCheck\PDFtkSetupCheck::class);

		$context->registerSetupCheck(\OCA\Libresign\SetupCheck\PopplerSetupCheck::class);
		$context->registerSetupCheck(\OCA\Libresign\SetupCheck\ImagickSetupCheck::class);

		$context->registerSetupCheck(\OCA\Libresign\SetupCheck\CertificateEngineSetupCheck::class);
	}
}
