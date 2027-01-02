<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ApplicationTemplateController;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\ApplicationArchiveService;
use OCA\Tables\Service\ApplicationTemplateService;
use OCA\Tables\Service\ManifestImportService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ApplicationTemplateControllerTest extends TestCase {
	private ApplicationTemplateService&MockObject $templates;
	private ManifestImportService&MockObject $importService;
	private ApplicationArchiveService&MockObject $archiveService;

	protected function setUp(): void {
		$this->templates = $this->createMock(ApplicationTemplateService::class);
		$this->importService = $this->createMock(ManifestImportService::class);
		$this->archiveService = $this->createMock(ApplicationArchiveService::class);
		$this->archiveService->method('importWithFiles')->willReturnCallback(
			static fn (array $manifest, array $files, string $userId, callable $import): mixed => $import($manifest)
		);
	}

	public function testIndexListsTheTemplates(): void {
		$list = [['slug' => 'case-management', 'name' => 'Case management', 'description' => '', 'icon' => null, 'tables' => ['cases']]];
		$this->templates->method('list')->willReturn($list);

		$response = $this->controller()->index();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($list, $response->getData());
	}

	public function testCreateImportsTheTemplateAsANewApplicationOfTheRequestingPerson(): void {
		$manifest = ['formatVersion' => 1, 'tables' => []];
		$this->templates->expects($this->once())->method('manifest')->with('case-management')->willReturn($manifest);
		$this->importService->expects($this->once())->method('importNew')->with($manifest, 'alice')->willReturn(['contextId' => 12]);

		$response = $this->controller()->create('case-management');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['contextId' => 12], $response->getData());
	}

	public function testCreateGivesTheNewApplicationTheNameThePersonChose(): void {
		$this->templates->method('manifest')->willReturn(['formatVersion' => 1, 'application' => ['slug' => 'case-management', 'name' => 'Case management'], 'tables' => []]);
		$this->importService->expects($this->once())->method('importNew')
			->with($this->callback(static fn (array $manifest): bool => $manifest['application']['name'] === 'Complaints 2027'), 'alice')
			->willReturn(['context' => 13]);

		$this->assertSame(['context' => 13], $this->controller()->create('case-management', '  Complaints 2027 ')->getData());
	}

	public function testCreateHandsTheTemplateFilesToTheImportOfTheRequestingPerson(): void {
		$manifest = ['formatVersion' => 1, 'tables' => []];
		$files = ['files/photos/van.png' => 'PNG'];
		$this->templates->method('manifest')->willReturn($manifest);
		$this->templates->expects($this->once())->method('files')->with('asset-management')->willReturn($files);
		$this->archiveService = $this->createMock(ApplicationArchiveService::class);
		$this->archiveService->expects($this->once())->method('importWithFiles')
			->with($manifest, $files, 'alice', $this->isType('callable'))
			->willReturn(['contextId' => 14]);

		$this->assertSame(['contextId' => 14], $this->controller()->create('asset-management')->getData());
	}

	public function testAnUnknownTemplateIsNotFoundAndImportsNothing(): void {
		$this->templates->method('manifest')->willThrowException(new NotFoundError('There is no application template nope'));
		$this->importService->expects($this->never())->method('importNew');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->create('nope')->getStatus());
	}

	public function testCreateIsRateLimited(): void {
		$this->assertCount(1, (new \ReflectionMethod(ApplicationTemplateController::class, 'create'))->getAttributes(UserRateLimit::class));
	}

	private function controller(): ApplicationTemplateController {
		return new ApplicationTemplateController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			'alice',
			$this->templates,
			$this->importService,
			$this->archiveService,
		);
	}
}
