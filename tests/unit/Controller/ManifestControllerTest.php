<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Controller\ManifestController;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Service\ApplicationArchiveService;
use OCA\Tables\Service\ManifestImportService;
use OCA\Tables\Service\ManifestService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ManifestControllerTest extends TestCase {
	private ManifestService&MockObject $service;
	private ApplicationArchiveService&MockObject $archive;

	protected function setUp(): void {
		$this->service = $this->createMock(ManifestService::class);
		$this->archive = $this->createMock(ApplicationArchiveService::class);
	}

	public function testExportRequiresManageOnAFixedContextNodeType(): void {
		$attributes = (new \ReflectionMethod(ManifestController::class, 'export'))->getAttributes(RequirePermission::class);

		$this->assertCount(1, $attributes);
		$this->assertSame(['permission' => Application::PERMISSION_MANAGE, 'type' => 'context', 'idParam' => 'contextId'], $attributes[0]->getArguments());
	}

	public function testArchiveExportRequiresManageOnAFixedContextNodeType(): void {
		$attributes = (new \ReflectionMethod(ManifestController::class, 'exportArchive'))->getAttributes(RequirePermission::class);

		$this->assertCount(1, $attributes);
		$this->assertSame(['permission' => Application::PERMISSION_MANAGE, 'type' => 'context', 'idParam' => 'contextId'], $attributes[0]->getArguments());
	}

	public function testArchiveExportIsAZipDownload(): void {
		$this->archive->expects($this->once())->method('export')->with(7, 'alice')->willReturn('PK-bytes');

		$response = $this->controller('alice')->exportArchive(7);

		$this->assertInstanceOf(DataDownloadResponse::class, $response);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('PK-bytes', $response->render());
	}

	public function testAReaderGetsNoArchive(): void {
		$this->archive->method('export')->willThrowException(new PermissionError('no'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller('reader')->exportArchive(7)->getStatus());
	}

	public function testPreviewAndImportRequireManageOnAFixedContextNodeType(): void {
		foreach (['preview', 'import'] as $method) {
			$attributes = (new \ReflectionMethod(ManifestController::class, $method))->getAttributes(RequirePermission::class);

			$this->assertCount(1, $attributes);
			$this->assertSame(['permission' => Application::PERMISSION_MANAGE, 'type' => 'context', 'idParam' => 'contextId'], $attributes[0]->getArguments());
		}
	}

	public function testImportingAsANewApplicationNeedsOnlyAnAccountAndIsRateLimited(): void {
		foreach (['previewNew', 'importNew'] as $method) {
			$this->assertSame([], (new \ReflectionMethod(ManifestController::class, $method))->getAttributes(RequirePermission::class));
		}
		$limit = (new \ReflectionMethod(ManifestController::class, 'importNew'))->getAttributes(\OCP\AppFramework\Http\Attribute\UserRateLimit::class);
		$this->assertCount(1, $limit);
	}

	public function testExportReturnsTheManifest(): void {
		$this->service->expects($this->once())->method('export')->with(7, 'alice')->willReturn(['formatVersion' => 1]);

		$response = $this->controller('alice')->export(7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['formatVersion' => 1], $response->getData());
	}

	public function testAReaderGetsForbidden(): void {
		$this->service->method('export')->willThrowException(new PermissionError('no'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller('reader')->export(7)->getStatus());
	}

	public function testAMissingApplicationIsNotFound(): void {
		$this->service->method('export')->willThrowException(new DoesNotExistException('gone'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller('alice')->export(7)->getStatus());
	}

	private function controller(string $userId): ManifestController {
		return new ManifestController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			$userId,
			$this->service,
			$this->createMock(ManifestImportService::class),
			$this->archive,
		);
	}
}
