<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OC\AppFramework\OCS\V2Response;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Controller\RowOCSController;
use OCA\Tables\Db\ApplicationNodeRelation;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowLock;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\View;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowLockedError;
use OCA\Tables\Errors\RowValidationError;
use OCA\Tables\Model\AggregateTarget;
use OCA\Tables\Model\RowDataInput;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Model\RowObjectInput;
use OCA\Tables\Service\AggregateService;
use OCA\Tables\Service\AggregationService;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\CalendarItemService;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ContactService;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationCellService;
use OCA\Tables\Service\RowAuditService;
use OCA\Tables\Service\RowLockService;
use OCA\Tables\Service\RowObjectSerializer;
use OCA\Tables\Service\RowObjectXmlShaper;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowRelationExtender;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RowOCSControllerTest extends TestCase {
	private AggregationService&MockObject $aggregationService;
	private const UUID = '0199e3a0-1f2b-7c3d-8e4f-5a6b7c8d9e0f';
	private const TARGET_UUID = '0199e3a0-1f2b-7c3d-8e4f-5a6b7c8d9e10';

	private RowService&MockObject $rowService;
	private TableService&MockObject $tableService;
	private FederationService&MockObject $federationService;
	private RowObjectSerializer&MockObject $rowObjectSerializer;
	private RowLockService&MockObject $rowLockService;
	private ContactService&MockObject $contactService;
	private RowAuditService&MockObject $rowAuditService;
	private CalendarItemService&MockObject $calendarItemService;
	private RelationCellService&MockObject $relationCellService;
	private ApplicationService&MockObject $contextService;
	private ViewService&MockObject $viewService;
	/** @var array<string, bool> */
	private array $deniedPermissions = [];
	private RowOCSController $controller;
	private ?string $responseFormat = 'json';

	protected function setUp(): void {
		$this->rowService = $this->createMock(RowService::class);
		$this->tableService = $this->createMock(TableService::class);
		$this->federationService = $this->createMock(FederationService::class);
		$this->rowObjectSerializer = $this->createMock(RowObjectSerializer::class);
		$this->rowLockService = $this->createMock(RowLockService::class);
		$this->contactService = $this->createMock(ContactService::class);
		$this->contactService->method('resolveCells')->willReturnArgument(0);
		$this->rowAuditService = $this->createMock(RowAuditService::class);
		$this->calendarItemService = $this->createMock(CalendarItemService::class);
		$this->calendarItemService->method('resolveCells')->willReturnArgument(0);
		$this->relationCellService = $this->createMock(RelationCellService::class);
		$this->contextService = $this->createMock(ApplicationService::class);
		$this->viewService = $this->createMock(ViewService::class);
		$permissionsService = $this->createMock(PermissionsService::class);
		foreach (['canAccessNodeById', 'canCreateRowsById', 'canUpdateRowsByTableId', 'canUpdateRowsByViewId', 'canDeleteRowsByTableId', 'canDeleteRowsByViewId'] as $check) {
			$permissionsService->method($check)->willReturnCallback(fn (): bool => !isset($this->deniedPermissions[$check]));
		}
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$request = $this->createMock(IRequest::class);
		$request->method('getFormat')->willReturnCallback(fn (): ?string => $this->responseFormat);
		$this->controller = new RowOCSController(
			$request,
			$this->createMock(LoggerInterface::class),
			$l10n,
			'user1',
			$this->rowService,
			$this->tableService,
			$this->viewService,
			$this->federationService,
			$this->contextService,
			$permissionsService,
			$this->rowObjectSerializer,
			new RowObjectXmlShaper(),
			new RowQueryResolver(),
			new RowRelationExtender($this->rowService, $this->rowObjectSerializer),
			$this->rowLockService,
			$this->contactService,
			$this->rowAuditService,
			$this->calendarItemService,
			new AggregateService($this->aggregationService = $this->createMock(AggregationService::class), $this->rowService, new RowQueryResolver(), $this->createMock(\OCP\IUserManager::class), $this->createMock(\OCA\Tables\Service\RelationService::class)),
			$this->relationCellService,
		);
	}

	public function testUpdateOfALockedRowAnswers423WithTheHolder(): void {
		$this->rowService->method('updateSet')->willThrowException(new RowLockedError($this->lock('alice')));

		$response = $this->controller->updateRow('tables', 3, 7, [['columnId' => 1, 'value' => 'x']]);

		$this->assertSame(Http::STATUS_LOCKED, $response->getStatus());
		$this->assertSame('alice', $response->getData()['lock']['userId']);
	}

	public function testGetRowSaysWhoHoldsTheLock(): void {
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$this->rowLockService->method('findActive')->with(7)->willReturn($this->lock('alice'));

		$response = $this->controller->getRow('tables', 3, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('alice', $response->getData()['lock']['userId']);
	}

	public function testGetRowWithoutALockSaysNull(): void {
		$this->rowService->method('findInNode')->willReturn($this->row(7));

		$response = $this->controller->getRow('tables', 3, 7);

		$this->assertArrayHasKey('lock', $response->getData());
		$this->assertNull($response->getData()['lock']);
	}

	public function testLockRowReturnsTheLock(): void {
		$this->rowLockService->expects($this->once())->method('take')->with(3, 7, 'user1', 60, 'table')->willReturn($this->lock('user1'));

		$response = $this->controller->lockRow('tables', 3, 7, 60);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('user1', $response->getData()['userId']);
	}

	public function testLockRowAsReaderIsForbidden(): void {
		$this->rowLockService->method('take')->willThrowException(new PermissionError('Locking this row is not allowed.'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->lockRow('tables', 3, 7)->getStatus());
	}

	public function testExtendRowLockAsReaderIsForbidden(): void {
		$this->rowLockService->method('extend')->willThrowException(new PermissionError('Locking this row is not allowed.'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->extendRowLock('tables', 3, 7)->getStatus());
	}

	public function testUnlockRowAsReaderIsForbidden(): void {
		$this->rowLockService->method('release')->willThrowException(new PermissionError('Locking this row is not allowed.'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->unlockRow('tables', 3, 7)->getStatus());
	}

	public function testLockRowHeldByAnotherAnswers423(): void {
		$this->rowLockService->method('take')->willThrowException(new RowLockedError($this->lock('alice')));

		$this->assertSame(Http::STATUS_LOCKED, $this->controller->lockRow('tables', 3, 7)->getStatus());
	}

	public function testUnlockRowReleases(): void {
		$this->rowLockService->expects($this->once())->method('release')->with(3, 7, 'user1', 'table');

		$response = $this->controller->unlockRow('tables', 3, 7);

		$this->assertSame(['lock' => null], $response->getData());
	}

	public function testLockRowThroughAViewLocksItInTheView(): void {
		$this->rowLockService->expects($this->once())->method('take')->with(5, 7, 'user1', null, 'view')->willReturn($this->lock('user1'));

		$this->assertSame(Http::STATUS_OK, $this->controller->lockRow('views', 5, 7)->getStatus());
	}

	public function testDeleteOfALockedRowAnswers423WithTheHolder(): void {
		$this->rowService->method('delete')->willThrowException(new RowLockedError($this->lock('alice')));

		$response = $this->controller->deleteRow('tables', 3, 7);

		$this->assertSame(Http::STATUS_LOCKED, $response->getStatus());
		$this->assertSame('alice', $response->getData()['lock']['userId']);
	}

	public function testGetRowsSaysWhoHoldsTheLockOfEachRow(): void {
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->row(7), $this->row(8)], 'total' => 2, 'extendColumnIds' => []]);
		$this->rowLockService->method('findActiveForRows')->with([7, 8])->willReturn([7 => $this->lock('alice')]);

		$results = $this->controller->getRows('views', 5)->getData()['results'];

		$this->assertSame('alice', $results[0]['lock']['userId']);
		$this->assertNull($results[1]['lock']);
	}

	public function testGetRowsInTheObjectShapeSaysWhoHoldsTheLock(): void {
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->row(7)], 'total' => 1, 'extendColumnIds' => []]);
		$this->rowObjectSerializer->method('serializeAll')->willReturn([['@self' => ['id' => 7, 'uuid' => self::UUID]]]);
		$this->rowLockService->method('findActiveForRows')->willReturn([7 => $this->lock('alice')]);

		$results = $this->controller->getRows('tables', 3, shape: 'object')->getData()['results'];

		$this->assertSame('alice', $results[0]['@self']['lockedBy']);
		$this->assertSame('2026-12-19T10:05:00+00:00', $results[0]['@self']['lockedUntil']);
	}

	public function testGetRowAuditPassesTheViewAndThePage(): void {
		$page = ['results' => [], 'total' => 0, 'limit' => 10, 'page' => 2, 'pages' => 1];
		$this->rowAuditService->expects($this->once())->method('findPage')->with(7, null, 5, 'user1', 2, 10)->willReturn($page);

		$response = $this->controller->getRowAudit('views', 5, 7, 2, 10);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($page, $response->getData());
	}

	public function testGetRowAuditOfAnUnreadableRowIsNotFound(): void {
		$this->rowAuditService->method('findPage')->willThrowException(new NotFoundError('Row not found.'));

		$response = $this->controller->getRowAudit('tables', 3, 7);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testGetRowAuditWithAnInvalidPageIsABadRequest(): void {
		$this->rowAuditService->method('findPage')->willThrowException(new BadRequestError('page and limit must be at least 1.'));

		$response = $this->controller->getRowAudit('tables', 3, 7, 0);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	private function lock(string $userId): RowLock {
		$lock = new RowLock();
		$lock->setRowId(7);
		$lock->setTableId(3);
		$lock->setUserId($userId);
		$lock->setExpiresAt(new \DateTime('2026-12-19T10:05:00+00:00'));
		return $lock;
	}

	private function row(int $rowId): Row2 {
		$row = new Row2();
		$row->setId($rowId);
		$row->setUuid(self::UUID);
		$row->setTableId(3);
		return $row;
	}

	public function testGetRowsReturnsAPage(): void {
		$this->rowService->expects($this->once())
			->method('findPage')
			->with(
				$this->callback(fn (RowListQuery $query): bool => $query->limit === 2 && $query->offset === 2 && $query->sort === [['field' => 'name', 'mode' => 'ASC']]),
				3,
				null,
				'user1',
			)
			->willReturn(['rows' => [$this->row(7)], 'total' => 5, 'extendColumnIds' => []]);

		$response = $this->controller->getRows('tables', 3, page: '2', limit: '2', sort: 'name');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		$this->assertSame(7, $data['results'][0]['id']);
		$this->assertSame('0199e3a0-1f2b-7c3d-8e4f-5a6b7c8d9e0f', $data['results'][0]['uuid']);
		$this->assertSame(['total' => 5, 'limit' => 2, 'page' => 2, 'pages' => 3], array_diff_key($data, ['results' => true]));
	}

	/**
	 * @return array<string, array{?string, string}>
	 */
	public static function shapeAndFormat(): array {
		return [
			'cells in JSON' => [null, 'json'],
			'object in JSON' => ['object', 'json'],
			'object in XML' => ['object', 'xml'],
		];
	}

	/**
	 * @dataProvider shapeAndFormat
	 */
	public function testRelationFilterAndSortDoNotDependOnTheShape(?string $shape, string $format): void {
		$this->responseFormat = $format;
		$this->rowService->expects($this->once())
			->method('findPage')
			->with(
				$this->callback(fn (RowListQuery $query): bool => $query->sort === [['field' => 'owner', 'mode' => 'DESC']]
					&& $query->filters === [['field' => 'owner', 'operator' => null, 'value' => '12']]),
				3,
				null,
				'user1',
			)
			->willReturn(['rows' => [$this->row(7)], 'total' => 1, 'extendColumnIds' => []]);
		$this->rowObjectSerializer->method('serializeAll')->willReturn([['@self' => ['id' => 7, 'uuid' => self::UUID], 'owner' => 12]]);

		$response = $this->controller->getRows('tables', 3, sort: '-owner', filter: ['owner' => '12'], shape: $shape);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(1, $response->getData()['total']);
		$this->assertCount(1, $response->getData()['results']);
	}

	public function testGetRowsOnAViewListsWithinTheView(): void {
		$this->rowService->expects($this->once())
			->method('findPage')
			->with($this->anything(), null, 5, 'user1')
			->willReturn(['rows' => [], 'total' => 0, 'extendColumnIds' => []]);

		$data = $this->controller->getRows('views', 5)->getData();

		$this->assertSame(['results' => [], 'total' => 0, 'limit' => 25, 'page' => 1, 'pages' => 1], $data);
	}

	public function testGetRowsRejectsInvalidParameters(): void {
		$this->rowService->expects($this->never())->method('findPage');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, limit: '0')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, page: '-1')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, filter: ['name' => ['like' => 'x']])->getStatus());
	}

	public function testGetRowsPassesResolutionErrorsOnAsBadRequest(): void {
		$this->rowService->method('findPage')->willThrowException(new BadRequestError('salary is not a column of this table or view.'));

		$response = $this->controller->getRows('tables', 3, fields: 'salary');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('salary is not a column of this table or view.', $response->getData()['message']);
	}

	public function testGetRowsRejectsAPageWhoseOffsetDoesNotFit(): void {
		$this->rowService->expects($this->never())->method('findPage');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, page: '99999999999999999', limit: '500')->getStatus());
	}

	public function testGetRowsIsForbiddenWithoutReadAccess(): void {
		$this->rowService->method('findPage')->willThrowException(new PermissionError('no read access to table id = 3'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->getRows('tables', 3)->getStatus());
	}

	public function testGetRowsReportsAMissingViewAsNotFound(): void {
		$this->rowService->method('findPage')->willThrowException(new NotFoundError('View not found.'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->getRows('views', 5)->getStatus());
	}

	public function testGetRowsIsNotSupportedOnAFederatedView(): void {
		$this->federationService->method('isNodeFederated')->with(5, 'view')->willReturn(true);
		$this->rowService->expects($this->never())->method('findPage');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('views', 5)->getStatus());
	}

	public function testAggregateCountsTheRowsOfAView(): void {
		$target = new AggregateTarget(3, [], [], 'user1', false, 'user1');
		$this->aggregationService->expects($this->once())->method('resolveTarget')->with(null, 5, null, null, 'user1')->willReturn($target);
		$this->aggregationService->method('value')->with($target, [])->willReturn(['rows' => 7, 'columns' => []]);

		$response = $this->controller->aggregate('views', 5);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['aggregate' => 'count', 'field' => null, 'value' => 7, 'rows' => 7, 'format' => null], $response->getData());
	}

	public function testAggregateWithGroupByGivesAValuePerGroup(): void {
		$status = new \OCA\Tables\Db\Column();
		$status->setId(5);
		$status->setTechnicalName('status');
		$status->setType('text');
		$target = new AggregateTarget(3, [5 => $status], [], 'user1', false, 'user1');
		$this->aggregationService->method('resolveTarget')->with(3, null, null, null, 'user1')->willReturn($target);
		$this->aggregationService->method('grouped')->willReturn([['key' => 'open', 'label' => null, 'type' => null, 'rows' => 4, 'columns' => []]]);

		$response = $this->controller->aggregate('tables', 3, 'count', null, null, null, 'status');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([['keys' => ['open'], 'labels' => ['open'], 'value' => 4]], $response->getData()['groups']);
	}

	public function testAggregateIsForbiddenWithoutReadAccess(): void {
		$this->aggregationService->method('resolveTarget')->willThrowException(new PermissionError('no read access to table id = 3'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->aggregate('tables', 3)->getStatus());
	}

	public function testAggregateRejectsAnUnknownAggregate(): void {
		$this->aggregationService->expects($this->never())->method('resolveTarget');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->aggregate('tables', 3, 'median', 'price')->getStatus());
	}

	public function testAggregateIsNotSupportedOnAFederatedTable(): void {
		$this->federationService->method('isNodeFederated')->with(3, 'table')->willReturn(true);
		$this->aggregationService->expects($this->never())->method('resolveTarget');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->aggregate('tables', 3)->getStatus());
	}

	public function testGetRowFindsTheRowWithinTheTable(): void {
		$this->rowService->expects($this->once())
			->method('findInNode')
			->with(7, 3, null, 'user1')
			->willReturn($this->row(7));

		$response = $this->controller->getRow('tables', 3, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(7, $response->getData()['id']);
	}

	public function testGetRowFindsTheRowWithinTheView(): void {
		$this->rowService->expects($this->once())
			->method('findInNode')
			->with(7, null, 5, 'user1')
			->willReturn($this->row(7));

		$this->assertSame(Http::STATUS_OK, $this->controller->getRow('views', 5, 7)->getStatus());
	}

	public function testGetRowReturnsNotFoundForARowOutsideTheNode(): void {
		$this->rowService->method('findInNode')->willThrowException(new NotFoundError('Row not found.'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->getRow('tables', 3, 7)->getStatus());
	}

	public function testGetRowIsNotSupportedOnAFederatedTable(): void {
		$this->federationService->method('isNodeFederated')->with(3, 'table')->willReturn(true);
		$this->rowService->expects($this->never())->method('findInNode');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRow('tables', 3, 7)->getStatus());
	}

	public function testGetRowInTheObjectShape(): void {
		$row = $this->row(7);
		$this->rowService->method('findInNode')->willReturn($row);
		$this->rowObjectSerializer->expects($this->once())
			->method('serialize')
			->with($row)
			->willReturn(['@self' => ['id' => 7], 'name' => 'Alice']);

		$response = $this->controller->getRow('tables', 3, 7, 'object');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('Alice', $response->getData()['name']);
	}

	public function testGetRowsInTheObjectShape(): void {
		$rows = [$this->row(7), $this->row(8)];
		$this->rowService->method('findPage')->willReturn(['rows' => $rows, 'total' => 2, 'extendColumnIds' => []]);
		$this->rowObjectSerializer->expects($this->once())
			->method('serializeAll')
			->with($rows)
			->willReturn([['name' => 'Alice'], ['name' => 'Bob']]);

		$data = $this->controller->getRows('tables', 3, shape: 'object')->getData();

		$unlocked = ['@self' => ['lockedBy' => null, 'lockedUntil' => null]];
		$this->assertSame([['name' => 'Alice'] + $unlocked, ['name' => 'Bob'] + $unlocked], $data['results']);
	}

	/**
	 * @return array<string, array{?string}>
	 */
	public static function xmlResponseFormat(): array {
		return [
			'format parameter or Accept header' => ['xml'],
			'neither, which OCS answers in XML' => [null],
			'a format OCS does not know' => ['yaml'],
		];
	}

	/**
	 * @dataProvider xmlResponseFormat
	 */
	public function testObjectShapeIsReadAsXmlForAnXmlResponse(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->row(7)], 'total' => 1, 'extendColumnIds' => []]);
		$object = ['@self' => ['id' => 7, 'uuid' => self::UUID, 'updatedBy' => null], 'name' => 'Alice', 'age' => null];
		$this->rowObjectSerializer->method('serialize')->willReturn($object);
		$this->rowObjectSerializer->method('serializeAll')->willReturn([$object]);
		$shaped = ['self' => ['@attributes' => ['id' => '7', 'uuid' => self::UUID]], 'name' => 'Alice', 'age' => ['@attributes' => ['nil' => 'true']]];

		$row = $this->controller->getRow('tables', 3, 7, 'object');
		$rows = $this->controller->getRows('tables', 3, shape: 'object');

		$this->assertSame(Http::STATUS_OK, $row->getStatus());
		$this->assertSame($shaped, $row->getData());
		$this->assertSame(Http::STATUS_OK, $rows->getStatus());
		$this->assertSame([$shaped], $rows->getData()['results']);
		$this->assertSame(['results', 'total', 'limit', 'page', 'pages'], array_keys($rows->getData()));
		$this->assertSame(1, $rows->getData()['total']);
		$xml = simplexml_load_string((new V2Response($row, 'xml'))->render());
		$this->assertSame('7', (string)$xml->data->self['id']);
		$this->assertSame(self::UUID, (string)$xml->data->self['uuid']);
		$this->assertNull($xml->data->self['rowId']);
		$this->assertSame('Alice', (string)$xml->data->name);
		$this->assertSame('true', (string)$xml->data->age['nil']);
	}

	/**
	 * @dataProvider xmlResponseFormat
	 */
	public function testAnObjectShapeWriteIsAnsweredAsXmlForAnXmlResponse(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->expects($this->once())->method('create')->willReturn($this->row(7));
		$this->rowService->expects($this->once())->method('updateSet')->willReturn($this->row(7));
		$this->rowObjectSerializer->method('serialize')->willReturn(['@self' => ['id' => 7, 'uuid' => null], 'done' => true]);

		foreach ([
			$this->controller->createRow('tables', 3, ['done' => true], 'object'),
			$this->controller->updateRow('tables', 3, 7, ['done' => true], 'object'),
		] as $response) {
			$this->assertSame(Http::STATUS_OK, $response->getStatus());
			$this->assertSame(['self' => ['@attributes' => ['id' => '7']], 'done' => 'true'], $response->getData());
		}
	}

	public function testTheObjectShapeIsNotShapedForXmlInAJsonResponse(): void {
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$object = ['@self' => ['id' => 7, 'uuid' => self::UUID, 'updatedBy' => null], 'done' => true, 'age' => null];
		$this->rowObjectSerializer->method('serialize')->willReturn($object);

		$object['@self']['lockedBy'] = null;
		$object['@self']['lockedUntil'] = null;
		$this->assertSame($object, $this->controller->getRow('tables', 3, 7, 'object')->getData());
	}

	/**
	 * @dataProvider xmlResponseFormat
	 */
	public function testTheCellsShapeIsNotShapedForXml(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$this->rowObjectSerializer->expects($this->never())->method('serialize');

		$this->assertSame($this->row(7)->jsonSerialize() + ['lock' => null], $this->controller->getRow('tables', 3, 7, 'cells')->getData());
	}

	/**
	 * @dataProvider xmlResponseFormat
	 */
	public function testInvalidValuesAreNamedInTheXmlResponse(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('create')->willThrowException(new RowValidationError(['age' => 'Expected a number.', 'first name' => 'There is no column with this technical name.']));
		$this->rowService->method('updateSet')->willThrowException(new RowValidationError(['age' => 'Expected a number.', 'first name' => 'There is no column with this technical name.']));

		foreach ([
			$this->controller->createRow('tables', 3, ['age' => 'many', 'first name' => 'x'], 'object'),
			$this->controller->updateRow('tables', 3, 7, ['age' => 'many', 'first name' => 'x'], 'object'),
		] as $response) {
			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			$xml = simplexml_load_string((new V2Response($response, 'xml'))->render());
			$this->assertSame('The row has 2 invalid values.', (string)$xml->data->message);
			$this->assertSame('Expected a number.', (string)$xml->data->errors->age);
			$this->assertSame('first name', (string)$xml->data->errors->element['name']);
			$this->assertSame('There is no column with this technical name.', (string)$xml->data->errors->element->value);
		}
	}

	public function testCellsShapeIsTheDefault(): void {
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->row(7)], 'total' => 1, 'extendColumnIds' => []]);
		$this->rowObjectSerializer->expects($this->never())->method('serialize');
		$this->rowObjectSerializer->expects($this->never())->method('serializeAll');

		$this->assertSame(7, $this->controller->getRow('tables', 3, 7)->getData()['id']);
		$this->assertSame(7, $this->controller->getRow('tables', 3, 7, 'cells')->getData()['id']);

		$this->assertSame(7, $this->controller->getRows('tables', 3)->getData()['results'][0]['id']);
		$this->assertSame(7, $this->controller->getRows('tables', 3, shape: 'cells')->getData()['results'][0]['id']);
	}

	public function testUnknownShapeIsABadRequest(): void {
		$this->rowService->expects($this->never())->method('findInNode');
		$this->rowService->expects($this->never())->method('findPage');
		$this->rowService->expects($this->never())->method('create');
		$this->rowService->expects($this->never())->method('updateSet');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRow('tables', 3, 7, 'flat')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, shape: 'flat')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createRow('tables', 3, ['name' => 'x'], 'flat')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow('tables', 3, 7, ['name' => 'x'], 'flat')->getStatus());
	}

	public function testCreateRowInTheObjectShapeKeepsTheTechnicalNames(): void {
		$row = $this->row(7);
		$this->rowService->expects($this->once())
			->method('create')
			->with(3, null, $this->callback(fn ($input): bool => $input instanceof RowObjectInput && $input->values === ['name' => 'Alice']))
			->willReturn($row);
		$this->rowObjectSerializer->method('serialize')->with($row)->willReturn(['name' => 'Alice']);

		$response = $this->controller->createRow('tables', 3, ['name' => 'Alice'], 'object');

		$this->assertSame(['name' => 'Alice'], $response->getData());
	}

	public function testInvalidValuesComeBackPerProperty(): void {
		$this->rowService->method('create')->willThrowException(new RowValidationError(['age' => 'Expected a number.']));

		$response = $this->controller->createRow('tables', 3, ['age' => 'many'], 'object');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('{"message":"The row has 1 invalid value.","errors":{"age":"Expected a number."}}', json_encode($response->getData()));
	}

	public function testInvalidValuesOfAnUpdateComeBackPerProperty(): void {
		$this->rowService->method('updateSet')->willThrowException(new RowValidationError(['age' => 'Expected a number.']));

		$response = $this->controller->updateRow('tables', 3, 7, ['age' => 'many'], 'object');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'The row has 1 invalid value.', 'errors' => ['age' => 'Expected a number.']], $response->getData());
	}

	public function testUpdateRowInTheObjectShape(): void {
		$row = $this->row(7);
		$this->rowService->expects($this->once())
			->method('updateSet')
			->with(7, null, $this->callback(fn ($input): bool => $input instanceof RowObjectInput && $input->values === ['name' => 'Bob']), 'user1', 3)
			->willReturn($row);
		$this->rowObjectSerializer->method('serialize')->willReturn(['name' => 'Bob']);

		$this->assertSame(['name' => 'Bob'], $this->controller->updateRow('tables', 3, 7, ['name' => 'Bob'], 'object')->getData());
	}

	public function testObjectShapeRefusesAList(): void {
		$this->rowService->expects($this->never())->method('create');
		$this->rowService->expects($this->never())->method('updateSet');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createRow('tables', 3, ['a'], 'object')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow('tables', 3, 7, ['a'], 'object')->getStatus());
	}

	public function testObjectShapeRefusesANumericPropertyName(): void {
		$this->rowService->expects($this->never())->method('create');
		$this->rowService->expects($this->never())->method('updateSet');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createRow('tables', 3, ['0' => 'x', 'name' => 'ok'], 'object')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow('tables', 3, 7, ['name' => 'ok', '-1' => 'x'], 'object')->getStatus());
	}

	public function testInvalidValuesAreNamedInTheJsonResponse(): void {
		$this->rowService->method('create')->willThrowException(new RowValidationError(['age' => 'Expected a number.', 'name' => 'Too long.']));

		$response = new V2Response($this->controller->createRow('tables', 3, ['age' => 'many', 'name' => 'x'], 'object'), 'json');

		$this->assertStringContainsString('"errors":{"age":"Expected a number.","name":"Too long."}', $response->render());
	}

	/**
	 * @return array<string, array{'tables'|'views'}>
	 */
	public static function nodeCollection(): array {
		return [
			'table' => ['tables'],
			'view' => ['views'],
		];
	}

	/**
	 * @dataProvider nodeCollection
	 */
	public function testObjectShapeIsRefusedOnAFederatedNode(string $nodeCollection): void {
		$this->federationService->method('isNodeFederated')->willReturn(true);
		$this->federationService->expects($this->never())->method('updateRow');
		$this->federationService->expects($this->never())->method('createRow');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow($nodeCollection, 3, 7, ['name' => 'Bob'], 'object')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createRow($nodeCollection, 3, ['name' => 'Bob'], 'object')->getStatus());
	}

	/**
	 * @dataProvider nodeCollection
	 */
	public function testFederationIsLookedUpOncePerWrite(string $nodeCollection): void {
		$this->federationService->expects($this->exactly(2))->method('isNodeFederated')->willReturn(false);
		$this->rowService->method('create')->willReturn($this->row(7));
		$this->rowService->method('updateSet')->willReturn($this->row(7));

		$this->assertSame(Http::STATUS_OK, $this->controller->createRow($nodeCollection, 3, ['name' => 'Bob'], 'object')->getStatus());
		$this->assertSame(Http::STATUS_OK, $this->controller->updateRow($nodeCollection, 3, 7, ['name' => 'Bob'], 'object')->getStatus());
	}

	/**
	 * A task with a relation owner to row 21 of table 40 and a text title.
	 */
	private function taskWithOwner(): Row2 {
		$owner = new Column();
		$owner->setId(2);
		$owner->setTechnicalName('owner');
		$owner->setType(Column::TYPE_RELATION);
		$owner->setCustomSettings(json_encode([Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => 40]));
		$title = new Column();
		$title->setId(1);
		$title->setTechnicalName('title');
		$title->setType(Column::TYPE_TEXT);

		$row = $this->row(7);
		$row->setData([['columnId' => 1, 'value' => 'task'], ['columnId' => 2, 'value' => 21]]);
		$row->setDataByAlias(['title' => ['columnId' => 1, 'value' => 'task'], 'owner' => ['columnId' => 2, 'value' => 21]]);
		$row->setColumnsByAlias(['title' => $title, 'owner' => $owner]);
		return $row;
	}

	private function expectOwnerTarget(int $requests = 1): void {
		$target = new Row2();
		$target->setId(21);
		$this->rowService->expects($this->exactly($requests))
			->method('findReadableRows')
			->with([21], 40, null, 'user1')
			->willReturn([21 => $target]);
		$this->rowObjectSerializer->method('serializeAll')->willReturnCallback(
			fn (array $rows): array => $rows[0]->getId() === 21
				? [['@self' => ['id' => 21, 'uuid' => self::TARGET_UUID], 'name' => 'Bob']]
				: [['@self' => ['id' => 7, 'uuid' => self::UUID], 'title' => 'task', 'owner' => 21]],
		);
		$this->rowObjectSerializer->method('serialize')->willReturn(['@self' => ['id' => 7, 'uuid' => self::UUID], 'title' => 'task', 'owner' => 21]);
	}

	public function testGetRowExtendsARelationInTheObjectShape(): void {
		$this->rowService->method('findInNode')->willReturn($this->taskWithOwner());
		$this->expectOwnerTarget();

		$response = $this->controller->getRow('tables', 3, 7, 'object', 'owner');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['@self' => ['id' => 21, 'uuid' => self::TARGET_UUID], 'name' => 'Bob'], $response->getData()['owner']);
		$this->assertSame('task', $response->getData()['title']);
	}

	public function testGetRowExtendsARelationInTheCellsShape(): void {
		$this->rowService->method('findInNode')->willReturn($this->taskWithOwner());
		$this->expectOwnerTarget();

		$data = $this->controller->getRow('tables', 3, 7, null, 'owner')->getData();

		$this->assertSame(['columnId' => 2, 'value' => ['@self' => ['id' => 21, 'uuid' => self::TARGET_UUID], 'name' => 'Bob']], $data['data'][1]);
		$this->assertSame('Bob', $data['dataByAlias']['owner']['value']['name']);
	}

	/**
	 * @dataProvider xmlResponseFormat
	 */
	public function testAnExtendedRelationIsANestedRowInXml(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('findInNode')->willReturn($this->taskWithOwner());
		$this->expectOwnerTarget(2);

		foreach ([$this->controller->getRow('tables', 3, 7, 'object', 'owner'), $this->controller->getRow('tables', 3, 7, 'cells', 'owner')] as $index => $response) {
			$xml = simplexml_load_string((new V2Response($response, 'xml'))->render());
			$owner = $index === 0 ? $xml->data->owner : $xml->data->data->element[1]->value;
			$this->assertSame('21', (string)$owner->self['id'], 'response ' . $index);
			$this->assertSame(self::TARGET_UUID, (string)$owner->self['uuid'], 'response ' . $index);
			$this->assertSame('Bob', (string)$owner->name, 'response ' . $index);
		}
	}

	public function testGetRowsExtendsTheRelationsOfAPage(): void {
		$this->rowService->method('findPage')
			->with($this->callback(fn (RowListQuery $query): bool => $query->extend->fields === ['owner']))
			->willReturn(['rows' => [$this->taskWithOwner()], 'total' => 1, 'extendColumnIds' => [2]]);
		$this->expectOwnerTarget();

		$objects = $this->controller->getRows('tables', 3, shape: 'object', extend: 'owner')->getData()['results'];
		$this->assertSame('Bob', $objects[0]['owner']['name']);
	}

	public function testAnUnreadableTargetIsNotExtended(): void {
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->taskWithOwner()], 'total' => 1, 'extendColumnIds' => [2]]);
		$this->rowService->method('findReadableRows')->willReturn([]);
		$this->rowObjectSerializer->method('serializeAll')->willReturn([['@self' => ['id' => 7, 'uuid' => self::UUID], 'title' => 'task', 'owner' => 21]]);

		$this->assertSame(21, $this->controller->getRows('tables', 3, shape: 'object', extend: 'owner')->getData()['results'][0]['owner']);
		$this->assertSame(21, $this->controller->getRows('tables', 3, extend: 'owner')->getData()['results'][0]['data'][1]['value']);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function invalidExtend(): array {
		return [
			'an unknown field' => ['salary', 'salary is not a column of this table or view.'],
			'a field that is no relation' => ['title', 'title is not a relation, only relations can be extended.'],
			'an empty entry' => ['owner,', 'extend contains an empty entry.'],
		];
	}

	/**
	 * @dataProvider invalidExtend
	 */
	public function testGetRowRefusesAnInvalidExtend(string $extend, string $message): void {
		$this->rowService->method('findInNode')->willReturn($this->taskWithOwner());
		$this->rowService->expects($this->never())->method('findReadableRows');

		$response = $this->controller->getRow('tables', 3, 7, 'object', $extend);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame($message, $response->getData()['message']);
	}

	public function testGetRowsRefusesAnExtendWithAnEmptyEntry(): void {
		$this->rowService->expects($this->never())->method('findPage');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, extend: ',')->getStatus());
	}

	public function testSetRelationWritesTheTargetAndReturnsTheRow(): void {
		$row = new \OCA\Tables\Db\Row2();
		$row->setId(12);
		$row->setTableId(3);
		$row->setData([]);
		$this->relationCellService->expects($this->once())->method('set')->with(3, 12, 7, 40, 'user1')->willReturn($row);

		$response = $this->controller->setRelation(3, 12, 7, 40);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(12, $response->getData()['id']);
	}

	public function testClearRelationWritesNull(): void {
		$row = new \OCA\Tables\Db\Row2();
		$row->setId(12);
		$row->setTableId(3);
		$row->setData([]);
		$this->relationCellService->expects($this->once())->method('set')->with(3, 12, 7, null, 'user1')->willReturn($row);

		$this->assertSame(Http::STATUS_OK, $this->controller->clearRelation(3, 12, 7)->getStatus());
	}

	public function testARelationWriteByAReaderIsForbidden(): void {
		$this->relationCellService->method('set')->willThrowException(new PermissionError('Update row is not allowed.'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->setRelation(3, 12, 7, 40)->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->clearRelation(3, 12, 7)->getStatus());
	}

	public function testARelationWriteOnAnUnknownRowOrColumnIsNotFound(): void {
		$this->relationCellService->method('set')->willThrowException(new \OCA\Tables\Errors\NotFoundError('Column not found.'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->setRelation(3, 12, 7, 40)->getStatus());
	}

	public function testARelationToARowOutsideTheTargetIsABadRequest(): void {
		$this->relationCellService->method('set')->willThrowException(new \OCA\Tables\Errors\BadRequestError('Relation value does not exist in the target table/view'));

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->setRelation(3, 12, 7, 999)->getStatus());
	}

	private function contextNode(int $nodeType, int $nodeId): void {
		$nodeRelation = new ApplicationNodeRelation();
		$nodeRelation->setNodeType($nodeType);
		$nodeRelation->setNodeId($nodeId);
		$this->contextService->method('resolveNode')->with('crm', 'clients', 'user1')->willReturn($nodeRelation);
	}

	public function testUpdateRowForwardsTheRowIdToAFederatedTable(): void {
		$table = new Table();
		$this->federationService->method('isNodeFederated')->willReturn(true);
		$this->tableService->method('find')->willReturn($table);
		$this->federationService->expects($this->once())
			->method('updateRow')
			->with($table, 7, [1 => 'value'])
			->willReturn(['id' => 7]);

		$this->assertSame(Http::STATUS_OK, $this->controller->updateRow('tables', 3, 7, [1 => 'value'])->getStatus());
	}

	public function testShowContextRowFindsTheRowWithinTheView(): void {
		$this->contextNode(Application::NODE_TYPE_VIEW, 5);
		$this->rowService->expects($this->once())
			->method('findInNode')
			->with(7, null, 5, 'user1')
			->willReturn($this->row(7));

		$response = $this->controller->showContextRow('crm', 'clients', 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(7, $response->getData()['id']);
	}

	public function testShowContextRowDoesNotFindARowOutsideTheNode(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->rowService->method('findInNode')->with(7, 3, null, 'user1')->willThrowException(new NotFoundError('Row not found.'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->showContextRow('crm', 'clients', 7)->getStatus());
	}

	public function testUpdateContextRowUpdatesTheRowOfTheTable(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->rowService->expects($this->once())
			->method('updateSet')
			->with(7, null, [1 => 'value'], 'user1', 3)
			->willReturn($this->row(7));

		$this->assertSame(Http::STATUS_OK, $this->controller->updateContextRow('crm', 'clients', 7, [1 => 'value'])->getStatus());
	}

	public function testDeleteContextRowDoesNotFindARowOfAnotherTable(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->rowService->method('delete')->with(7, null, 'user1', 3)->willThrowException(new NotFoundError('Row not found.'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->deleteContextRow('crm', 'clients', 7)->getStatus());
	}

	public static function contextRouteProvider(): array {
		return [
			'index' => [static fn (RowOCSController $controller) => $controller->indexContextRows('crm', 'clients')],
			'show' => [static fn (RowOCSController $controller) => $controller->showContextRow('crm', 'clients', 7)],
			'create' => [static fn (RowOCSController $controller) => $controller->createContextRow('crm', 'clients', [1 => 'value'])],
			'update' => [static fn (RowOCSController $controller) => $controller->updateContextRow('crm', 'clients', 7, [1 => 'value'])],
			'delete' => [static fn (RowOCSController $controller) => $controller->deleteContextRow('crm', 'clients', 7)],
		];
	}

	public static function resolveNodeFailureProvider(): array {
		$cases = [];
		foreach (self::contextRouteProvider() as $route => [$call]) {
			$cases[$route . ', unknown context or node'] = [$call, new NotFoundError('not found'), Http::STATUS_NOT_FOUND];
			$cases[$route . ', database failure'] = [$call, new \Exception('database'), Http::STATUS_INTERNAL_SERVER_ERROR];
		}
		return $cases;
	}

	/**
	 * @dataProvider resolveNodeFailureProvider
	 */
	public function testContextRouteReportsAFailedSlugLookupWithoutTouchingRows(\Closure $call, \Exception $failure, int $expectedStatus): void {
		$this->contextService->method('resolveNode')->with('crm', 'clients', 'user1')->willThrowException($failure);
		foreach (['findAllByTable', 'findAllByView', 'findInNode', 'create', 'updateSet', 'delete'] as $method) {
			$this->rowService->expects($this->never())->method($method);
		}

		$this->assertSame($expectedStatus, $call($this->controller)->getStatus());
	}

	public function testIndexContextRowsListsTheRowsOfTheTable(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$rows = [$this->row(7)];
		$this->rowService->expects($this->once())
			->method('findAllByTable')
			->with(3, 'user1', 10, 20)
			->willReturn($rows);
		$this->rowService->expects($this->never())->method('findAllByView');
		$this->rowService->method('formatRows')->with($rows)->willReturn([['id' => 7]]);

		$response = $this->controller->indexContextRows('crm', 'clients', 10, 20);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([['id' => 7]], $response->getData());
	}

	public function testIndexContextRowsListsTheRowsOfTheView(): void {
		$this->contextNode(Application::NODE_TYPE_VIEW, 5);
		$this->rowService->expects($this->once())
			->method('findAllByView')
			->with(5, 'user1', null, null)
			->willReturn([]);
		$this->rowService->expects($this->never())->method('findAllByTable');
		$this->rowService->method('formatRows')->willReturn([]);

		$this->assertSame(Http::STATUS_OK, $this->controller->indexContextRows('crm', 'clients')->getStatus());
	}

	public function testIndexContextRowsIsForbiddenWithoutReadAccessToTheNode(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->rowService->method('findAllByTable')->willThrowException(new PermissionError('no read access'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->indexContextRows('crm', 'clients')->getStatus());
	}

	public function testShowContextRowDoesNotFindANodeTheUserCannotAccess(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->deniedPermissions['canAccessNodeById'] = true;
		$this->rowService->expects($this->never())->method('findInNode');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->showContextRow('crm', 'clients', 7)->getStatus());
	}

	public function testCreateContextRowCreatesTheRowInTheTable(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->rowService->expects($this->once())
			->method('create')
			->with(3, null, $this->callback(static fn (RowDataInput $input) => $input->hasColumn(1) && $input[0]['value'] === 'value'))
			->willReturn($this->row(7));

		$response = $this->controller->createContextRow('crm', 'clients', ['1' => 'value']);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(7, $response->getData()['id']);
	}

	public function testCreateContextRowCreatesTheRowInTheViewFromAJsonString(): void {
		$this->contextNode(Application::NODE_TYPE_VIEW, 5);
		$this->rowService->expects($this->once())
			->method('create')
			->with(null, 5, $this->callback(static fn (RowDataInput $input) => $input->hasColumn(2)))
			->willReturn($this->row(7));

		$this->assertSame(Http::STATUS_OK, $this->controller->createContextRow('crm', 'clients', '{"2": "value"}')->getStatus());
	}

	public function testCreateContextRowRejectsDataThatIsNoMap(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->rowService->expects($this->never())->method('create');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createContextRow('crm', 'clients', 'not json')->getStatus());
	}

	public function testCreateContextRowIsForbiddenWithoutCreateAccessToTheNode(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->rowService->method('create')->willThrowException(new PermissionError('no create access'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->createContextRow('crm', 'clients', [1 => 'value'])->getStatus());
	}

	public function testCreateContextRowForwardsToAFederatedTable(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$table = new Table();
		$this->federationService->method('isNodeFederated')->with(3, 'table')->willReturn(true);
		$this->tableService->method('find')->with(3, true)->willReturn($table);
		$this->federationService->expects($this->once())
			->method('createRow')
			->with($table, [1 => 'value'])
			->willReturn(['id' => 7]);
		$this->rowService->expects($this->never())->method('create');

		$this->assertSame(Http::STATUS_OK, $this->controller->createContextRow('crm', 'clients', [1 => 'value'])->getStatus());
	}

	public function testUpdateContextRowIsForbiddenWithoutUpdateAccessToTheNode(): void {
		$this->contextNode(Application::NODE_TYPE_VIEW, 5);
		$this->rowService->method('updateSet')->willThrowException(new PermissionError('no update access'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->updateContextRow('crm', 'clients', 7, [1 => 'value'])->getStatus());
	}

	public function testUpdateContextRowForwardsTheRowIdToAFederatedTable(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$table = new Table();
		$this->federationService->method('isNodeFederated')->willReturn(true);
		$this->tableService->method('find')->with(3, true)->willReturn($table);
		$this->federationService->expects($this->once())
			->method('updateRow')
			->with($table, 7, [1 => 'value'])
			->willReturn(['id' => 7]);

		$this->assertSame(Http::STATUS_OK, $this->controller->updateContextRow('crm', 'clients', 7, [1 => 'value'])->getStatus());
	}

	public function testDeleteContextRowDeletesTheRowOfTheViewByItsId(): void {
		$this->contextNode(Application::NODE_TYPE_VIEW, 5);
		$this->rowService->expects($this->once())
			->method('delete')
			->with(7, 5, 'user1', null)
			->willReturn($this->row(7));

		$this->assertSame(Http::STATUS_OK, $this->controller->deleteContextRow('crm', 'clients', 7)->getStatus());
	}

	public function testDeleteContextRowIsForbiddenWithoutDeleteAccessToTheNode(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->rowService->method('delete')->willThrowException(new PermissionError('no delete access'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->deleteContextRow('crm', 'clients', 7)->getStatus());
	}

	public function testDeleteContextRowReportsAnInternalError(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->rowService->method('delete')->willThrowException(new InternalError('database'));

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $this->controller->deleteContextRow('crm', 'clients', 7)->getStatus());
	}

	public static function deniedContextRouteProvider(): array {
		return [
			'create on a table' => [Application::NODE_TYPE_TABLE, 'canCreateRowsById', static fn (RowOCSController $controller) => $controller->createContextRow('crm', 'clients', [1 => 'value'])],
			'update on a table' => [Application::NODE_TYPE_TABLE, 'canUpdateRowsByTableId', static fn (RowOCSController $controller) => $controller->updateContextRow('crm', 'clients', 7, [1 => 'value'])],
			'update on a view' => [Application::NODE_TYPE_VIEW, 'canUpdateRowsByViewId', static fn (RowOCSController $controller) => $controller->updateContextRow('crm', 'clients', 7, [1 => 'value'])],
			'delete on a table' => [Application::NODE_TYPE_TABLE, 'canDeleteRowsByTableId', static fn (RowOCSController $controller) => $controller->deleteContextRow('crm', 'clients', 7)],
			'delete on a view' => [Application::NODE_TYPE_VIEW, 'canDeleteRowsByViewId', static fn (RowOCSController $controller) => $controller->deleteContextRow('crm', 'clients', 7)],
		];
	}

	/**
	 * @dataProvider deniedContextRouteProvider
	 */
	public function testContextRouteIsForbiddenWithoutTheRowPermissionAlsoOnAFederatedNode(int $nodeType, string $deniedCheck, \Closure $call): void {
		$this->contextNode($nodeType, 3);
		$this->deniedPermissions[$deniedCheck] = true;
		$this->federationService->method('isNodeFederated')->willReturn(true);
		$this->tableService->method('find')->willReturn(new Table());
		$this->viewService->method('find')->willReturn(new View());
		foreach (['createRow', 'updateRow', 'deleteRow'] as $method) {
			$this->federationService->expects($this->never())->method($method);
		}
		foreach (['create', 'updateSet', 'delete'] as $method) {
			$this->rowService->expects($this->never())->method($method);
		}

		$this->assertSame(Http::STATUS_FORBIDDEN, $call($this->controller)->getStatus());
	}

	public function testContextRouteDoesNotFindANodeTheUserCannotAccess(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->deniedPermissions['canAccessNodeById'] = true;
		$this->rowService->expects($this->never())->method('findAllByTable');

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->indexContextRows('crm', 'clients')->getStatus());
	}

	public function testIndexContextRowsForwardsToAFederatedTable(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$table = new Table();
		$this->federationService->method('isNodeFederated')->with(3, 'table')->willReturn(true);
		$this->tableService->method('find')->with(3, true)->willReturn($table);
		$this->federationService->expects($this->once())
			->method('getRows')
			->with($table, 10, 20)
			->willReturn([['id' => 7]]);
		$this->rowService->expects($this->never())->method('findAllByTable');

		$response = $this->controller->indexContextRows('crm', 'clients', 10, 20);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([['id' => 7]], $response->getData());
	}

	public function testIndexContextRowsForwardsToAFederatedView(): void {
		$this->contextNode(Application::NODE_TYPE_VIEW, 5);
		$view = new View();
		$this->federationService->method('isNodeFederated')->with(5, 'view')->willReturn(true);
		$this->viewService->method('find')->with(5, false, 'user1')->willReturn($view);
		$this->federationService->expects($this->once())->method('getRows')->with($view, null, null)->willReturn([]);

		$this->assertSame(Http::STATUS_OK, $this->controller->indexContextRows('crm', 'clients')->getStatus());
	}

	public function testShowContextRowRejectsAFederatedTable(): void {
		$this->contextNode(Application::NODE_TYPE_TABLE, 3);
		$this->federationService->method('isNodeFederated')->with(3, 'table')->willReturn(true);
		$this->rowService->expects($this->never())->method('findInNode');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->showContextRow('crm', 'clients', 7)->getStatus());
	}

	public function testAnOutdatedUpdateIsAConflict(): void {
		$this->rowService->method('updateSet')->willThrowException(new ConflictError('The row was changed after it was read.'));

		$response = $this->controller->updateRow('tables', 3, 7, ['@self' => ['updatedAt' => '2000-01-01T00:00:00Z'], 'age' => 31], 'object');

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame(['message' => 'The row was changed after it was read.'], $response->getData());
	}
}
