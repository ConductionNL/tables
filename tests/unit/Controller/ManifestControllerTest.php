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
use OCA\Tables\Service\BuildiqManifestConverter;
use OCA\Tables\Service\ManifestImportService;
use OCA\Tables\Service\ManifestService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ManifestControllerTest extends TestCase {
	private ManifestService&MockObject $service;
	private ManifestImportService&MockObject $importService;

	protected function setUp(): void {
		$this->service = $this->createMock(ManifestService::class);
		$this->importService = $this->createMock(ManifestImportService::class);
	}

	public function testExportRequiresManageOnAFixedContextNodeType(): void {
		$attributes = (new \ReflectionMethod(ManifestController::class, 'export'))->getAttributes(RequirePermission::class);

		$this->assertCount(1, $attributes);
		$this->assertSame(['permission' => Application::PERMISSION_MANAGE, 'type' => 'context', 'idParam' => 'contextId'], $attributes[0]->getArguments());
	}

	public function testABuildiqPackageIsMappedBeforeTheImportAndTheResponseListsWhatWasDropped(): void {
		$package = ['source' => 'buildiq', 'app' => ['name' => 'Desk'], 'schemas' => ['Thing' => ['properties' => ['name' => ['type' => 'string'], 'shape' => ['type' => 'object']]]]];
		$this->importService->expects($this->once())->method('importNew')
			->with($this->callback(static fn (array $manifest): bool => $manifest['format'] === 'nextcloud-tables-application' && $manifest['tables'][0]['slug'] === 'thing'), 'alice')
			->willReturn(['context' => 9]);

		$response = $this->controller('alice')->importNew($package, 'buildiq');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(9, $response->getData()['context']);
		$this->assertSame(['schemas.Thing.properties.shape', 'app.icon'], array_column($response->getData()['dropped'], 'path'));
	}

	public function testABuildiqPackageIsPreviewedAndImportedIntoAnApplicationBehindItsPermissionCheck(): void {
		$package = ['source' => 'buildiq', 'app' => ['name' => 'Desk', 'icon' => 'folder'], 'schemas' => ['Thing' => ['properties' => ['name' => ['type' => 'string']]]]];
		$isMapped = static fn (array $manifest): bool => $manifest['format'] === 'nextcloud-tables-application' && $manifest['tables'][0]['slug'] === 'thing';
		$this->importService->expects($this->once())->method('preview')->with(7, $this->callback($isMapped), 'alice', false)->willReturn(['tables' => []]);
		$this->importService->expects($this->once())->method('import')->with(7, $this->callback($isMapped), 'alice', false)->willReturn(['tables' => []]);

		$this->assertSame(['tables' => [], 'dropped' => []], $this->controller('alice')->preview(7, $package, false, 'buildiq')->getData());
		$this->assertSame(['tables' => [], 'dropped' => []], $this->controller('alice')->import(7, $package, false, 'buildiq')->getData());
		foreach (['preview', 'import'] as $method) {
			$attributes = (new \ReflectionMethod(ManifestController::class, $method))->getAttributes(RequirePermission::class);
			$this->assertSame(['permission' => Application::PERMISSION_MANAGE, 'type' => 'context', 'idParam' => 'contextId'], $attributes[0]->getArguments());
		}
	}

	public function testATablesManifestIsImportedUnchangedAndReportsNothingDropped(): void {
		$this->importService->expects($this->once())->method('previewNew')->with(['format' => 'nextcloud-tables-application'])->willReturn(['tables' => []]);

		$this->assertSame(['tables' => []], $this->controller('alice')->previewNew(['format' => 'nextcloud-tables-application'])->getData());
	}

	public function testAnUnknownSourceIsABadRequestAndImportsNothing(): void {
		$this->importService->expects($this->never())->method('importNew');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller('alice')->importNew([], 'airtable')->getStatus());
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
			$this->importService,
			new BuildiqManifestConverter(),
		);
	}
}
