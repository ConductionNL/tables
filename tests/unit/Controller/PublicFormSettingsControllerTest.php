<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\PublicFormSettingsController;
use OCA\Tables\Service\PublicFormService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

final class PublicFormSettingsControllerTest extends TestCase {
	public function testAnAdministratorTurnsPublicFormsOn(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())->method('setValueBool')->with('tables', PublicFormService::CONFIG_KEY, true);
		$controller = new PublicFormSettingsController($this->createMock(IRequest::class), $appConfig);

		$this->assertSame(['enabled' => true], $controller->update(true)->getData());
	}

	public function testOnlyAnAdministratorMayChangeIt(): void {
		$method = new \ReflectionMethod(PublicFormSettingsController::class, 'update');

		$this->assertSame([], $method->getAttributes(NoAdminRequired::class));
	}
}
