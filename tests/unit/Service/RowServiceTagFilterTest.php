<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCA\Tables\Service\TagService;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class RowServiceTagFilterTest extends TestCase {
	private RowService $service;
	private TagService&MockObject $tagService;
	private Row2Mapper&MockObject $rows;

	protected function setUp(): void {
		$column = new Column();
		$column->setId(4);
		$column->setTableId(5);
		$column->setTitle('Labels');
		$column->setTechnicalName('labels');
		$column->setType(Column::TYPE_TAG);
		$column->setSubtype('');
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('findAllByTable')->willReturn([$column]);
		$table = new Table();
		$table->setId(5);
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturn($table);
		$permissions = $this->createMock(PermissionsService::class);
		$permissions->method('canReadRowsByElementId')->willReturn(true);
		$this->rows = $this->createMock(Row2Mapper::class);
		$this->rows->method('findAll')->willReturn([]);
		$this->tagService = $this->createMock(TagService::class);

		$this->service = new RowService(new NullLogger(), 'alice', $permissions, $columnMapper,
			$this->createMock(ViewMapper::class), $tableMapper, $this->rows, $this->createMock(IEventDispatcher::class),
			$this->createMock(ColumnsHelper::class), $this->createMock(ActivityManager::class), $this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class), new RowQueryResolver(), $this->createMock(RowObjectInputConverter::class), $this->tagService, $this->createMock(\OCA\Tables\Service\SearchIndexService::class),
			$this->createMock(\OCA\Tables\Service\RowLockService::class),
			$this->createMock(\OCA\Tables\Service\FormatValueValidator::class), new \OCA\Tables\Service\ColumnDefaults($this->createMock(\OCP\IDateTimeZone::class)), new \OCA\Tables\RowAudit\RowWriteTransaction($this->createMock(\OCP\IDBConnection::class), $this->createMock(\OCA\Tables\Listener\RowAuditListener::class)));
	}

	public function testARequestCannotFilterByATagTheUserCannotSee(): void {
		$this->tagService->method('findByIds')->with([9], 'alice')->willThrowException(new BadRequestError('There is no tag with id 9.'));
		$this->rows->expects($this->never())->method('findAll');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('There is no tag with id 9.');

		$this->service->findPage(self::query('labels', '9'), 5, null, 'alice');
	}

	public function testARequestFiltersByATagTheUserCanSee(): void {
		$this->tagService->expects($this->once())->method('findByIds')->with([7], 'alice')->willReturn([]);

		$this->assertSame([], $this->service->findPage(self::query('labels', '7'), 5, null, 'alice')['rows']);
	}

	private static function query(string $field, string $value): RowListQuery {
		return RowListQuery::createFromRequest(null, null, null, null, null, null, [$field => $value]);
	}
}
