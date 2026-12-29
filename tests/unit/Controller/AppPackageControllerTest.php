<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use InvalidArgumentException;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Controller\AppPackageController;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Service\AppPackageService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AppPackageControllerTest extends TestCase {
	private AppPackageService&MockObject $service;

	protected function setUp(): void {
		$this->service = $this->createMock(AppPackageService::class);
	}

	public function testGeneratingRequiresManageOnAFixedContextNodeTypeAndIsRateLimited(): void {
		$method = new \ReflectionMethod(AppPackageController::class, 'generate');
		$attributes = $method->getAttributes(RequirePermission::class);
		$this->assertCount(1, $attributes);
		$this->assertSame(['permission' => Application::PERMISSION_MANAGE, 'type' => 'context', 'idParam' => 'contextId'], $attributes[0]->getArguments());
		$this->assertCount(1, $method->getAttributes(UserRateLimit::class));
	}

	public function testTheManagerDownloadsTheZip(): void {
		$this->service->expects($this->once())->method('generate')->with(7, 'alice', '1.0.0')
			->willReturn(['fileName' => 'tables_app_crm-1.0.0.zip', 'content' => 'PK']);

		$response = $this->controller('alice')->generate(7, '1.0.0');

		$this->assertInstanceOf(DataDownloadResponse::class, $response);
		$this->assertSame('PK', $response->render());
		$this->assertStringContainsString('tables_app_crm-1.0.0.zip', $response->getHeaders()['Content-Disposition']);
	}

	public function testAReaderGets403(): void {
		$this->service->method('generate')->willThrowException(new PermissionError('no manage right'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller('reader')->generate(7, '1.0.0')->getStatus());
	}

	public function testAWrongVersionGets400(): void {
		$this->service->method('generate')->willThrowException(new InvalidArgumentException('bad version'));

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller('alice')->generate(7, '1')->getStatus());
	}

	private function controller(string $userId): AppPackageController {
		return new AppPackageController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			$userId,
			$this->service,
		);
	}
}
