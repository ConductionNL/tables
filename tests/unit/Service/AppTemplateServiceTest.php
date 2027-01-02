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
use OCP\IGroupManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AppTemplateServiceTest extends TestCase {
	private AppTemplateMapper&MockObject $mapper;
	private ManifestService&MockObject $manifestService;
	private ManifestImportService&MockObject $importService;
	private IGroupManager&MockObject $groupManager;
	private AppTemplateService $service;

	protected function setUp(): void {
		$this->mapper = $this->createMock(AppTemplateMapper::class);
		$this->manifestService = $this->createMock(ManifestService::class);
		$this->importService = $this->createMock(ManifestImportService::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1766130000);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('isAdmin')->willReturnCallback(static fn (string $userId): bool => $userId === 'admin');
		$this->service = new AppTemplateService($this->mapper, $this->manifestService, $this->importService, $timeFactory, $this->groupManager);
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

		$this->assertSame(['id' => 3, 'name' => 'Case handling', 'ownerId' => 'alice', 'createdAt' => 1766130000, 'instanceWide' => false, 'hasRows' => false], $listed);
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
		$this->mapper->method('findUsable')->with('alice')->willReturn([$own]);
		$onlyAlice = static function (int $id, string $userId) use ($own): AppTemplate {
			if ($id === 3 && $userId === 'alice') {
				return $own;
			}
			throw new DoesNotExistException('none');
		};
		$this->mapper->method('findOwned')->willReturnCallback($onlyAlice);
		$this->mapper->method('findUsableById')->willReturnCallback($onlyAlice);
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
		$this->mapper->method('findUsableById')->with(3, 'alice')->willReturn($own);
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
		$this->mapper->method('findUsableById')->willThrowException(new DoesNotExistException('none'));
		$this->importService->expects($this->never())->method('importNew');

		$this->expectException(NotFoundError::class);
		$this->service->createApplication(3, 'bob');
	}

	public function testTheTemplatesOfADeletedUserAreRemoved(): void {
		$this->mapper->expects($this->once())->method('deleteByOwner')->with('alice')->willReturn(2);

		$this->assertSame(2, $this->service->deleteForUser('alice'));
	}

	public function testOnlyAnAdminListsEveryTemplate(): void {
		$this->mapper->method('findAllListed')->willReturn([$this->template(3, 'alice'), $this->template(4, 'bob')]);

		$this->assertSame([3, 4], array_column($this->service->findAll('admin'), 'id'));
		$this->expectException(PermissionError::class);
		$this->service->findAll('alice');
	}

	public function testAnAdminMakesATemplateInstanceWide(): void {
		$template = $this->template(3, 'alice');
		$this->mapper->method('findById')->with(3)->willReturn($template);
		$this->mapper->expects($this->once())->method('update')->with($template)->willReturnArgument(0);

		$this->assertTrue($this->service->setInstanceWide(3, 'admin', true)['instanceWide']);
		$this->assertTrue($template->getInstanceWide());
	}

	public function testAnInstanceWideTemplateHandsOutNoRowsAndGetsThemBackWhenTakenBack(): void {
		$template = $this->template(3, 'alice');
		$manifest = ['tables' => [], 'rows' => ['cases' => [['uuid' => '01890a5d-ac96-774b-bcce-b302099a8001', 'cells' => ['name' => 'Secret case']]]]];
		$template->setManifestArray($manifest);
		$this->assertTrue($template->jsonSerialize()['hasRows']);
		$this->mapper->method('findById')->with(3)->willReturn($template);
		$this->mapper->method('update')->with($template)->willReturnArgument(0);
		$this->mapper->method('findUsableById')->with(3, 'bob')->willReturn($template);
		$imported = [];
		$this->importService->method('importNew')->willReturnCallback(static function (array $manifest) use (&$imported): array {
			$imported[] = $manifest;
			return ['context' => 14, 'plan' => [], 'tables' => [], 'menuSkipped' => [], 'missingGroups' => []];
		});

		$listed = $this->service->setInstanceWide(3, 'admin', true);
		$this->assertSame([true, false], [$listed['instanceWide'], $listed['hasRows']]);
		$this->assertSame(['tables' => []], $this->service->manifest(3, 'bob'));
		$this->service->createApplication(3, 'bob');
		$this->assertSame([['tables' => []]], $imported);

		$listed = $this->service->setInstanceWide(3, 'admin', false);
		$this->assertSame([false, true], [$listed['instanceWide'], $listed['hasRows']]);
		$this->assertSame($manifest, $this->service->manifest(3, 'bob'));
	}

	public function testATemplateCarriesNoFileNoContactNoCalendarItemAndNoRelationToARowOutsideIt(): void {
		$own = '01890a5d-ac96-774b-bcce-b302099a8001';
		$other = '01890a5d-ac96-774b-bcce-b302099a8002';
		$outside = '01890a5d-ac96-774b-bcce-b302099a8099';
		$manifest = [
			'tables' => [['slug' => 'cases', 'columns' => [
				['technicalName' => 'name', 'type' => 'text'],
				['technicalName' => 'photo', 'type' => 'file'],
				['technicalName' => 'client', 'type' => 'text', 'subtype' => 'contact'],
				['technicalName' => 'hearing', 'type' => 'text', 'subtype' => 'calendar'],
				['technicalName' => 'site', 'type' => 'text', 'subtype' => 'link'],
				['technicalName' => 'parent', 'type' => 'relation'],
				['technicalName' => 'related', 'type' => 'relation'],
			]]],
			'rows' => ['cases' => [
				['uuid' => $own, 'cells' => ['name' => 'One', 'photo' => ['id' => 512, 'name' => 'van.png'], 'client' => 'contact-uid-1', 'hearing' => 'event-uid-1', 'site' => 'https://example.com', 'parent' => $outside, 'related' => [$other, $outside]]],
				['uuid' => $other, 'cells' => ['name' => 'Two', 'parent' => $own]],
			]],
		];
		$this->manifestService->method('export')->willReturn($manifest);
		$stored = null;
		$this->mapper->method('insert')->willReturnCallback(static function (AppTemplate $template) use (&$stored): AppTemplate {
			$template->setId(3);
			$stored = $template;
			return $template;
		});

		$this->service->save(7, 'alice', 'Cases', ['cases']);

		$this->assertSame([
			['uuid' => $own, 'cells' => ['name' => 'One', 'site' => 'https://example.com', 'related' => [$other]]],
			['uuid' => $other, 'cells' => ['name' => 'Two', 'parent' => $own]],
		], $stored->getManifestArray()['rows']['cases']);
	}

	public function testOnlyAnAdminMakesATemplateInstanceWide(): void {
		$this->mapper->expects($this->never())->method('findById');
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->service->setInstanceWide(3, 'alice', true);
	}

	public function testAnInstanceWideTemplateIsUsableByEveryoneButDeletedOnlyByItsOwner(): void {
		$shared = $this->template(3, 'alice');
		$shared->setInstanceWide(true);
		$this->mapper->method('findUsable')->with('bob')->willReturn([$shared]);
		$this->mapper->method('findUsableById')->with(3, 'bob')->willReturn($shared);
		$this->mapper->method('findOwned')->willThrowException(new DoesNotExistException('none'));
		$this->mapper->expects($this->never())->method('delete');
		$this->importService->expects($this->once())->method('importNew')->with($shared->getManifestArray(), 'bob')
			->willReturn(['context' => 14, 'plan' => [], 'tables' => [], 'menuSkipped' => []]);

		$this->assertSame([['id' => 3, 'instanceWide' => true]], array_map(static fn (array $t): array => ['id' => $t['id'], 'instanceWide' => $t['instanceWide']], $this->service->findForUser('bob')));
		$this->assertSame(14, $this->service->createApplication(3, 'bob')['context']);
		$this->expectException(NotFoundError::class);
		$this->service->delete(3, 'bob');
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
