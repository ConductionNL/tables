<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\PageFilterService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class PageFilterServiceTest extends TestCase {
	private PageMapper&MockObject $pageMapper;
	private IUserConfig&MockObject $userConfig;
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
			return $page;
		});
		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->service = new PageFilterService($this->pageMapper, new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)), $this->userConfig);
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
}
