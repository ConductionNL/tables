<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\AppTemplate;
use OCA\Tables\Db\AppTemplateMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\AppTemplateService;
use OCA\Tables\Service\ManifestImportService;
use OCA\Tables\Service\ManifestService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AppTemplateServiceTest extends TestCase {
	private AppTemplateMapper&MockObject $mapper;
	private ManifestService&MockObject $manifestService;
	private ManifestImportService&MockObject $importService;
	private AppTemplateService $service;

	protected function setUp(): void {
		$this->mapper = $this->createMock(AppTemplateMapper::class);
		$this->manifestService = $this->createMock(ManifestService::class);
		$this->importService = $this->createMock(ManifestImportService::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1766130000);
		$this->service = new AppTemplateService($this->mapper, $this->manifestService, $this->importService, $timeFactory);
	}

	public function testSavingStoresTheManifestOfTheApplicationUnderTheUser(): void {
		$manifest = ['application' => ['slug' => 'cases'], 'tables' => []];
		$this->manifestService->expects($this->once())->method('export')->with(7, 'alice', ['cases'])->willReturn($manifest);
		$stored = null;
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(static function (AppTemplate $template) use (&$stored): AppTemplate {
			$template->setId(3);
			$stored = $template;
			return $template;
		});

		$listed = $this->service->save(7, 'alice', '  Case handling ', ['cases']);

		$this->assertSame(['id' => 3, 'name' => 'Case handling', 'ownerId' => 'alice', 'createdAt' => 1766130000], $listed);
		$this->assertSame($manifest, $stored->getManifestArray());
	}

	public function testATemplateHasAName(): void {
		$this->manifestService->expects($this->never())->method('export');
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->service->save(7, 'alice', '   ');
	}

	public function testAUserWhoMayNotManageTheApplicationSavesNothing(): void {
		$this->manifestService->method('export')->willThrowException(new PermissionError('PermissionError: can not export application 7'));
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(PermissionError::class);
		$this->service->save(7, 'bob', 'Copy');
	}

	public function testOnlyOwnTemplatesAreListedReadAndDeleted(): void {
		$own = $this->template(3, 'alice');
		$this->mapper->method('findByOwner')->with('alice')->willReturn([$own]);
		$this->mapper->method('findOwned')->willReturnCallback(static function (int $id, string $ownerId) use ($own): AppTemplate {
			if ($id === 3 && $ownerId === 'alice') {
				return $own;
			}
			throw new DoesNotExistException('none');
		});
		$this->mapper->expects($this->once())->method('delete')->with($own);

		$this->assertSame([3], array_column($this->service->findForUser('alice'), 'id'));
		$this->assertSame(['tables' => []], $this->service->manifest(3, 'alice'));
		foreach (['read' => fn () => $this->service->manifest(3, 'bob'), 'delete' => fn () => $this->service->delete(3, 'bob')] as $case => $call) {
			try {
				$call();
				$this->fail('bob could ' . $case . ' the template of alice.');
			} catch (NotFoundError) {
				$this->addToAssertionCount(1);
			}
		}
		$this->assertSame(3, $this->service->delete(3, 'alice')['id']);
	}

	public function testAnApplicationIsCreatedFromTheTemplateUnderTheGivenName(): void {
		$own = $this->template(3, 'alice');
		$own->setManifestArray(['application' => ['slug' => 'cases', 'name' => 'Cases'], 'tables' => []]);
		$this->mapper->method('findOwned')->with(3, 'alice')->willReturn($own);
		$imported = [];
		$this->importService->expects($this->exactly(2))->method('importNew')->willReturnCallback(static function (array $manifest, string $userId) use (&$imported): array {
			$imported[] = [$manifest['application']['name'], $userId];
			return ['context' => 12, 'plan' => [], 'tables' => [], 'menuSkipped' => []];
		});

		$this->assertSame(12, $this->service->createApplication(3, 'alice', ' Cases 2027 ')['context']);
		$this->service->createApplication(3, 'alice');

		$this->assertSame([['Cases 2027', 'alice'], ['Cases', 'alice']], $imported);
	}

	public function testNoApplicationIsCreatedFromSomeoneElsesTemplate(): void {
		$this->mapper->method('findOwned')->willThrowException(new DoesNotExistException('none'));
		$this->importService->expects($this->never())->method('importNew');

		$this->expectException(NotFoundError::class);
		$this->service->createApplication(3, 'bob');
	}

	public function testTheTemplatesOfADeletedUserAreRemoved(): void {
		$this->mapper->expects($this->once())->method('deleteByOwner')->with('alice')->willReturn(2);

		$this->assertSame(2, $this->service->deleteForUser('alice'));
	}

	private function template(int $id, string $ownerId): AppTemplate {
		$template = new AppTemplate();
		$template->setId($id);
		$template->setName('Case handling');
		$template->setOwnerId($ownerId);
		$template->setCreatedAt(1766130000);
		$template->setManifestArray(['tables' => []]);
		return $template;
	}
}
