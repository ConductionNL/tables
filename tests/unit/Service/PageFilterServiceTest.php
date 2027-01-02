<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Widget;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\PageFilterService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\WidgetColumnGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class PageFilterServiceTest extends TestCase {
	private PageMapper&MockObject $pageMapper;
	private IUserConfig&MockObject $userConfig;
	private WidgetMapper&MockObject $widgetMapper;
	private PageFilterService $service;

	protected function setUp(): void {
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->pageMapper->method('findById')->willReturnCallback(function (int $id): Page {
			if ($id === 404) {
				throw new DoesNotExistException('gone');
			}
			$page = new Page();
			$page->setId($id);
			$page->setContextId(7);
			if ($id === 42) {
				$page->setGroupsList(['hr']);
			}
			return $page;
		});
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->widgetMapper = $this->createMock(WidgetMapper::class);
		$this->widgetMapper->method('findByPageIds')->willReturn([
			self::widget(['pageFilter' => 'follow'], 31),
			self::widget(['pageFilter' => 'follow'], 32),
			self::widget(['pageFilter' => 'ignore'], 33),
		]);
		$guard = $this->createMock(WidgetColumnGuard::class);
		$guard->method('fieldsOf')->willReturnMap([
			[31, ['createdAt', '11', 'status', '12', 'amount']],
			[32, ['createdAt', '21', 'status']],
			[33, ['createdAt', '41', 'owner']],
		]);
		$this->service = new PageFilterService($this->pageMapper, new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)), $this->userConfig, $this->widgetMapper, $guard, $this->permissions(), $this->userHelper());
	}

	public function testKeepsTheFilterAsJsonTextPerUserAndPage(): void {
		$this->userConfig->expects($this->once())->method('setValueString')
			->with('alice', 'tables', 'page_filter_2', '[{"field":"status","operator":"","value":"open"}]', true);

		$this->assertSame([['field' => 'status', 'operator' => '', 'value' => 'open']], $this->service->set(7, 2, 'alice', [['field' => 'status', 'value' => 'open']]));
	}

	public function testAnEmptyFilterIsForgotten(): void {
		$this->userConfig->expects($this->never())->method('setValueString');
		$this->userConfig->expects($this->once())->method('deleteUserConfig')->with('alice', 'tables', 'page_filter_2');

		$this->assertSame([], $this->service->set(7, 2, 'alice', []));
	}

	public function testReadsTheKeptFilterAndDropsOneThatNoLongerFits(): void {
		$this->userConfig->method('getValueString')->willReturnOnConsecutiveCalls('[{"field":"status","operator":"is-equal","value":"open"}]', '[{"field":"status","operator":"like","value":"open"}]', 'not json');

		$this->assertSame([['field' => 'status', 'operator' => 'is-equal', 'value' => 'open']], $this->service->get(7, 2, 'alice'));
		$this->assertSame([], $this->service->get(7, 2, 'alice'));
		$this->assertSame([], $this->service->get(7, 2, 'alice'));
	}

	public function testAKeptFilterOnAFieldAFollowingSourceNoLongerHasIsDropped(): void {
		$this->userConfig->method('getValueString')->willReturn('[{"field":"status","operator":"is-equal","value":"open"},{"field":"amount","operator":"is-equal","value":"3"}]');

		$this->assertSame([['field' => 'status', 'operator' => 'is-equal', 'value' => 'open']], $this->service->get(7, 2, 'alice'));
	}

	public function testAKeptFilterOnAPageWithoutFollowersReadsAsNoFilter(): void {
		$widgetMapper = $this->createMock(WidgetMapper::class);
		$widgetMapper->method('findByPageIds')->willReturn([self::widget(['pageFilter' => 'ignore'], 33)]);
		$service = new PageFilterService($this->pageMapper, new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)), $this->userConfig, $widgetMapper, $this->createMock(WidgetColumnGuard::class), $this->permissions(), $this->userHelper());
		$this->userConfig->method('getValueString')->willReturn('[{"field":"status","operator":"is-equal","value":"open"}]');

		$this->assertSame([], $service->get(7, 2, 'alice'));
	}

	public function testRefusesAPageOfAnotherApplicationOrAMissingPage(): void {
		foreach ([[8, 2], [7, 404]] as [$contextId, $pageId]) {
			try {
				$this->service->get($contextId, $pageId, 'alice');
				$this->fail('read the filter of page ' . $pageId . ' in application ' . $contextId);
			} catch (NotFoundError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testAPageLimitedToGroupsTheUserIsInNoneOfIsNotFound(): void {
		$this->userConfig->expects($this->never())->method('getValueString');
		$this->userConfig->expects($this->never())->method('setValueString');

		foreach ([fn () => $this->service->get(7, 42, 'bob'), fn () => $this->service->set(7, 42, 'bob', [['field' => 'status', 'value' => 'open']])] as $call) {
			try {
				$call();
				$this->fail('A page hidden from the user answered.');
			} catch (NotFoundError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testAPageLimitedToAGroupOfTheUserOrSeenByAManagerAnswers(): void {
		$this->userConfig->method('getValueString')->willReturn('[]');

		$this->assertSame([], $this->service->get(7, 42, 'carol'));
		$this->assertSame([], $this->service->get(7, 42, 'manager'));
	}

	public function testRefusesAnInvalidFilter(): void {
		$this->expectException(BadRequestError::class);
		$this->service->set(7, 2, 'alice', [['field' => 'status', 'operator' => 'like', 'value' => 'open']]);
	}

	public function testDeletingPagesForgetsTheirFiltersForEveryUser(): void {
		$this->userConfig->expects($this->exactly(2))->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			$this->assertContains($key, ['page_filter_2', 'page_filter_3']);
		});

		$this->service->deleteForPages([2, 3]);
	}

	private static function widget(array $settings, ?int $nodeRelId): Widget {
		$widget = new Widget();
		$widget->setSettings(json_encode($settings));
		$widget->setNodeRelId($nodeRelId);
		return $widget;
	}

	public function testAFieldEveryFollowingSourceHasIsKept(): void {
		$this->userConfig->expects($this->once())->method('setValueString');

		$this->assertSame([['field' => 'createdAt', 'operator' => 'is-greater-than', 'value' => '2026-01-01']], $this->service->set(7, 2, 'alice', [['field' => 'createdAt', 'operator' => 'is-greater-than', 'value' => '2026-01-01']]));
	}

	public function testAFieldThatIsMissingInOneFollowingSourceIsRefused(): void {
		$this->userConfig->expects($this->never())->method('setValueString');
		foreach (['nosuch', 'amount', 'owner'] as $field) {
			try {
				$this->service->set(7, 2, 'alice', [['field' => $field, 'value' => 'x']]);
				$this->fail('kept a filter on ' . $field);
			} catch (BadRequestError $e) {
				$this->assertStringContainsString($field, $e->getMessage());
			}
		}
	}

	public function testAFilterOnAPageWithoutFollowersIsRefused(): void {
		$widgetMapper = $this->createMock(WidgetMapper::class);
		$widgetMapper->method('findByPageIds')->willReturn([self::widget(['pageFilter' => 'ignore'], 33)]);
		$service = new PageFilterService($this->pageMapper, new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)), $this->userConfig, $widgetMapper, $this->createMock(WidgetColumnGuard::class), $this->permissions(), $this->userHelper());

		$this->expectException(BadRequestError::class);
		$service->set(7, 2, 'alice', [['field' => 'status', 'value' => 'open']]);
	}

	private function permissions(): PermissionsService {
		$permissions = $this->createMock(PermissionsService::class);
		$permissions->method('canManageContextById')->willReturnCallback(static fn (int $contextId, string $userId): bool => $userId === 'manager');
		return $permissions;
	}

	private function userHelper(): UserHelper {
		$userHelper = $this->createMock(UserHelper::class);
		$userHelper->method('getGroupIdsForUser')->willReturnCallback(static fn (string $userId): array => $userId === 'carol' ? ['hr'] : []);
		return $userHelper;
	}
}
