<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Controller\ManifestController;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Service\ApplicationArchiveService;
use OCA\Tables\Service\BuildiqManifestConverter;
use OCA\Tables\Service\ManifestImportService;
use OCA\Tables\Service\ManifestService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ManifestControllerTest extends TestCase {
	private ManifestService&MockObject $service;
	private ApplicationArchiveService&MockObject $archive;
	private ManifestImportService&MockObject $importService;
	private IRequest&MockObject $request;

	protected function setUp(): void {
		$this->service = $this->createMock(ManifestService::class);
		$this->archive = $this->createMock(ApplicationArchiveService::class);
		$this->importService = $this->createMock(ManifestImportService::class);
		$this->request = $this->createMock(IRequest::class);
	}

	public function testExportRequiresManageOnAFixedContextNodeType(): void {
		$attributes = (new \ReflectionMethod(ManifestController::class, 'export'))->getAttributes(RequirePermission::class);

		$this->assertCount(1, $attributes);
		$this->assertSame(['permission' => Application::PERMISSION_MANAGE, 'type' => 'context', 'idParam' => 'contextId'], $attributes[0]->getArguments());
	}

	public function testABuildiqPackageIsMappedBeforeTheImportAndTheResponseListsWhatWasDropped(): void {
		$package = ['source' => 'buildiq', 'app' => ['name' => 'Desk'], 'schemas' => ['Thing' => ['properties' => ['name' => ['type' => 'string'], 'shape' => ['type' => 'object']]]]];
		$this->importService->expects($this->once())->method('importNewOrUpdate')
			->with($this->callback(static fn (array $manifest): bool => $manifest['format'] === 'nextcloud-tables-application' && $manifest['tables'][0]['slug'] === 'thing'), 'alice')
			->willReturn(['context' => 9, 'updated' => false]);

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

	public function testArchiveExportRequiresManageOnAFixedContextNodeType(): void {
		$attributes = (new \ReflectionMethod(ManifestController::class, 'exportArchive'))->getAttributes(RequirePermission::class);

		$this->assertCount(1, $attributes);
		$this->assertSame(['permission' => Application::PERMISSION_MANAGE, 'type' => 'context', 'idParam' => 'contextId'], $attributes[0]->getArguments());
	}

	public function testArchiveExportIsAnApplicationFileDownload(): void {
		$stream = fopen('php://memory', 'w+b');
		fwrite($stream, 'PK-bytes');
		rewind($stream);
		$this->archive->expects($this->once())->method('exportFile')->with(7, 'alice')->willReturn(['name' => 'Case management', 'stream' => $stream, 'size' => 8]);

		$response = $this->controller('alice')->exportArchive(7);

		$this->assertInstanceOf(StreamResponse::class, $response);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$headers = $response->getHeaders();
		$this->assertSame('application/vnd.nextcloud.tables.app+zip', $headers['Content-Type']);
		$this->assertStringStartsWith('attachment; filename="Case management.tablesapp"', $headers['Content-Disposition']);
		$this->assertSame('8', $headers['Content-Length']);
	}

	public function testAnArchiveOverTheImportLimitIsABadRequest(): void {
		$this->archive->method('exportFile')->willThrowException(new BadRequestError('The application archive would be larger than the size limit'));

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller('alice')->exportArchive(7)->getStatus());
	}

	public function testAReaderGetsNoArchive(): void {
		$this->archive->method('exportFile')->willThrowException(new PermissionError('no'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller('reader')->exportArchive(7)->getStatus());
	}

	public function testArchiveImportIntoAnApplicationRequiresManageAndIsRateLimited(): void {
		$method = new \ReflectionMethod(ManifestController::class, 'importArchive');
		$attributes = $method->getAttributes(RequirePermission::class);

		$this->assertCount(1, $attributes);
		$this->assertSame(['permission' => Application::PERMISSION_MANAGE, 'type' => 'context', 'idParam' => 'contextId'], $attributes[0]->getArguments());
		$this->assertCount(1, $method->getAttributes(\OCP\AppFramework\Http\Attribute\UserRateLimit::class));
	}

	public function testArchiveImportAsANewApplicationNeedsOnlyAnAccountAndIsRateLimited(): void {
		$method = new \ReflectionMethod(ManifestController::class, 'importArchiveNew');

		$this->assertSame([], $method->getAttributes(RequirePermission::class));
		$this->assertCount(1, $method->getAttributes(\OCP\AppFramework\Http\Attribute\UserRateLimit::class));
	}

	public function testAnUploadedArchiveIsReadAndImported(): void {
		$this->request->method('getUploadedFile')->with('archive')->willReturn(['tmp_name' => '/tmp/upload', 'error' => UPLOAD_ERR_OK]);
		$this->archive->expects($this->once())->method('import')->with('/tmp/upload', 'alice')
			->willReturnCallback(static fn (string $path, string $userId, callable $import): mixed => $import(['formatVersion' => 1]));
		$this->importService->expects($this->once())->method('import')->with(7, ['formatVersion' => 1], 'alice', true)->willReturn(['rows' => []]);

		$response = $this->controller('alice')->importArchive(7, true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['rows' => []], $response->getData());
	}

	public function testAnArchiveImportedAsANewApplicationTakesTheGivenName(): void {
		$this->request->method('getUploadedFile')->with('archive')->willReturn(['tmp_name' => '/tmp/upload', 'error' => UPLOAD_ERR_OK]);
		$this->archive->expects($this->once())->method('import')
			->willReturnCallback(static fn (string $path, string $userId, callable $import): mixed => $import(['application' => ['name' => 'Case management']]));
		$this->importService->expects($this->once())->method('importNew')->with(['application' => ['name' => 'Case management copy']], 'alice')->willReturn(['context' => 9]);

		$this->assertSame(['context' => 9], $this->controller('alice')->importArchiveNew('Case management copy')->getData());
	}

	public function testAMissingUploadIsABadRequestAndImportsNothing(): void {
		$this->request->method('getUploadedFile')->willReturn(null);
		$this->importService->expects($this->never())->method('importNew');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller('alice')->importArchiveNew()->getStatus());
	}

	public function testAFailedUploadIsABadRequest(): void {
		$this->request->method('getUploadedFile')->willReturn(['tmp_name' => '/tmp/upload', 'error' => UPLOAD_ERR_PARTIAL]);
		$this->archive->expects($this->never())->method('import');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller('alice')->importArchive(7)->getStatus());
	}

	public function testAReaderImportingAnArchiveGetsForbidden(): void {
		$this->request->method('getUploadedFile')->willReturn(['tmp_name' => '/tmp/upload', 'error' => UPLOAD_ERR_OK]);
		$this->archive->method('import')->willReturnCallback(static fn (string $path, string $userId, callable $import): mixed => $import(['formatVersion' => 1]));
		$this->importService->method('import')->willThrowException(new PermissionError('no'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller('reader')->importArchive(7)->getStatus());
	}

	public function testAnArchiveRefusedByTheImportIsABadRequest(): void {
		$this->request->method('getUploadedFile')->willReturn(['tmp_name' => '/tmp/upload', 'error' => UPLOAD_ERR_OK]);
		$this->archive->method('import')->willThrowException(new \OCA\Tables\Errors\BadRequestError('too large'));

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller('alice')->importArchiveNew()->getStatus());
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

	public function testARequestWithoutAManifestIsABadRequestWithAMessage(): void {
		$response = $this->controller('alice')->preview(1);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertStringContainsString('no manifest', $response->getData()['message']);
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

	public function testAnArchivePreviewReadsTheUploadAndCountsTheRowsWithoutImporting(): void {
		$this->request->method('getUploadedFile')->with('archive')->willReturn(['tmp_name' => '/tmp/upload', 'error' => UPLOAD_ERR_OK]);
		$manifest = ['formatVersion' => 1, 'application' => ['name' => 'Case management'], 'tables' => [['slug' => 'cases']], 'rows' => ['cases' => [['uuid' => 'a'], ['uuid' => 'b']]]];
		$this->archive->expects($this->once())->method('read')->with('/tmp/upload')->willReturn($manifest);
		$this->archive->expects($this->never())->method('import');
		$this->importService->expects($this->once())->method('previewNew')->with($manifest)->willReturn(['tables' => [['slug' => 'cases', 'action' => 'create']]]);
		$this->importService->expects($this->never())->method('importNew');

		$response = $this->controller('alice')->previewArchiveNew();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['tables' => [['slug' => 'cases', 'action' => 'create']], 'rowCounts' => ['cases' => 2], 'application' => ['name' => 'Case management']], $response->getData());
	}

	public function testAnArchivePreviewWithoutAnUploadIsABadRequest(): void {
		$this->request->method('getUploadedFile')->willReturn(null);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller('alice')->previewArchiveNew()->getStatus());
	}

	private function controller(string $userId): ManifestController {
		return new ManifestController(
			$this->request,
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			$userId,
			$this->service,
			$this->importService,
			new BuildiqManifestConverter(),
			$this->archive,
		);
	}
}
