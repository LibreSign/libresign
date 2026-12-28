<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Libresign\Tests\Integration\Service\Signing\External;

use OC\AppFramework\Services\AppConfig as LibresignAppConfig;
use OC\AppFramework\Utility\SimpleContainer;
use OCA\Libresign\AppInfo\Application;
use OCA\Libresign\Service\Notification\NotificationEventRouter;
use OCA\Libresign\Service\Notification\NotificationModuleCatalog;

trait FreshLibresignServices {
	private function forgetServicesResolvedByOtherTests(): void {
		$appContainer = \OC::$server->getRegisteredAppContainer(Application::APP_ID);
		$resolvedServices = (new \ReflectionProperty(SimpleContainer::class, 'container'))->getValue($appContainer);
		$replacedServices = (new \ReflectionProperty(\Test\TestCase::class, 'services'))->getValue($this);
		$servicesTheContainerCannotRebuild = [NotificationModuleCatalog::class, NotificationEventRouter::class];
		foreach ($resolvedServices->keys() as $service) {
			$isRebuildable = str_starts_with($service, 'OCA\\Libresign\\')
				&& class_exists($service)
				&& !in_array($service, $servicesTheContainerCannotRebuild, true);
			if ($service === LibresignAppConfig::class || ($isRebuildable && !isset($replacedServices[$service]))) {
				unset($resolvedServices[$service]);
			}
		}
	}
}
