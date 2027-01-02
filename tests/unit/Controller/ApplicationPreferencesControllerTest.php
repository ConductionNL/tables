<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Controller\ApplicationPreferencesController;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Service\ApplicationPreferencesService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

class ApplicationPreferencesControllerTest extends TestCase {
	private const PREFERENCES = ['contextId' => 7, 'preferences' => ['menuCollapsed' => true]];

	private ApplicationPreferencesController $controller;
	private ApplicationPreferencesService&MockObject $service;

	protected function setUp(): void {
		parent::setUp();
		$this->service = $this->createMock(ApplicationPreferencesService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new ApplicationPreferencesController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
			'alice',
			$this->service,
		);
	}

	public function testBothRoutesAskTheServiceForTheSignedInUser(): void {
		$this->service->expects($this->once())->method('get')->with(7, 'alice')->willReturn(self::PREFERENCES);
		$this->service->expects($this->once())->method('set')->with(7, ['menuCollapsed' => true], 'alice')->willReturn(self::PREFERENCES);

		foreach ([$this->controller->show(7), $this->controller->update(7, ['menuCollapsed' => true])] as $response) {
			$this->assertSame([Http::STATUS_OK, self::PREFERENCES], [$response->getStatus(), $response->getData()]);
		}
	}

	public function testBothRoutesNeedReadOnTheApplication(): void {
		foreach (['show', 'update'] as $method) {
			$attributes = (new ReflectionMethod(ApplicationPreferencesController::class, $method))->getAttributes(RequirePermission::class);
			$this->assertCount(1, $attributes, $method);
			$arguments = $attributes[0]->getArguments();
			$this->assertSame([Application::PERMISSION_READ, 'context', 'contextId'], [$arguments['permission'], $arguments['type'], $arguments['idParam']], $method);
		}
	}

	public function testSomeoneWhoCannotOpenTheApplicationGets404(): void {
		$this->service->method('get')->willThrowException(new NotFoundError('Application not found'));
		$this->service->method('set')->willThrowException(new NotFoundError('Application not found'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->show(7)->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->update(7, ['a' => 1])->getStatus());
	}

	public function testInvalidPreferencesGet400(): void {
		$this->service->method('set')->willThrowException(new BadRequestError('Preferences must be an object of named values'));

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->update(7, ['a', 'b'])->getStatus());
	}
}
