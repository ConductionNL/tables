<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OC\AppFramework\OCS\V2Response;
use OCA\Tables\Controller\RowOCSController;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowDeleteRefusedError;
use OCA\Tables\Errors\RowValidationError;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Model\RowObjectInput;
use OCA\Tables\Service\FederationService;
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
	private const UUID = '0199e3a0-1f2b-7c3d-8e4f-5a6b7c8d9e0f';

	private RowService&MockObject $rowService;
	private TableService&MockObject $tableService;
	private FederationService&MockObject $federationService;
	private RowObjectSerializer&MockObject $rowObjectSerializer;
	private RowOCSController $controller;
	private ?string $responseFormat = 'json';

	protected function setUp(): void {
		$this->rowService = $this->createMock(RowService::class);
		$this->tableService = $this->createMock(TableService::class);
		$this->federationService = $this->createMock(FederationService::class);
		$this->rowObjectSerializer = $this->createMock(RowObjectSerializer::class);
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
			$this->createMock(ViewService::class),
			$this->federationService,
			$this->rowObjectSerializer,
			new RowObjectXmlShaper(),
			new RowQueryResolver($this->createMock(RowSleeveMapper::class), $this->createMock(ViewMapper::class), $this->createMock(LoggerInterface::class)),
			new RowRelationExtender($this->rowService, $this->rowObjectSerializer),
		);
	}

	private function row(int $rowId): Row2 {
		$row = new Row2();
		$row->setId($rowId);
		$row->setUuid(self::UUID);
		$row->setTableId(3);
		return $row;
	}

	public function testGetRowResolvesTheIdentifierWithinTheTable(): void {
		$this->rowService->expects($this->once())
			->method('resolveRowId')
			->with(self::UUID, 3, null)
			->willReturn(7);
		$this->rowService->expects($this->once())
			->method('findInNode')
			->with(7, 3, null, 'user1')
			->willReturn($this->row(7));

		$response = $this->controller->getRow('tables', 3, self::UUID);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(self::UUID, $response->getData()['uuid']);
	}

	public function testGetRowResolvesTheIdentifierWithinTheView(): void {
		$this->rowService->expects($this->once())
			->method('resolveRowId')
			->with('7', null, 5)
			->willReturn(7);
		$this->rowService->method('findInNode')->with(7, null, 5, 'user1')->willReturn($this->row(7));

		$this->assertSame(Http::STATUS_OK, $this->controller->getRow('views', 5, '7')->getStatus());
	}

	public function testGetRowReturnsNotFoundForAUuidOfAnotherTable(): void {
		$this->rowService->method('resolveRowId')->willThrowException(new NotFoundError('Row not found.'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->getRow('tables', 3, self::UUID)->getStatus());
	}

	public function testGetRowIsNotSupportedOnAFederatedTable(): void {
		$this->federationService->method('isNodeFederated')->with(3, 'table')->willReturn(true);
		$this->rowService->expects($this->never())->method('findInNode');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRow('tables', 3, '7')->getStatus());
	}

	public function testUpdateRowUsesTheResolvedRowId(): void {
		$this->rowService->method('resolveRowId')->with(self::UUID, 3, null)->willReturn(7);
		$this->rowService->expects($this->once())
			->method('updateSet')
			->with(7, null, [1 => 'value'], 'user1', 3)
			->willReturn($this->row(7));

		$response = $this->controller->updateRow('tables', 3, self::UUID, [1 => 'value']);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testUpdateRowRejectsAnInvalidIdentifier(): void {
		$this->rowService->method('resolveRowId')->willThrowException(new BadRequestError('invalid'));
		$this->rowService->expects($this->never())->method('updateSet');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow('tables', 3, 'not-a-row', [])->getStatus());
	}

	public function testUpdateRowForwardsAnIntegerIdToAFederatedTable(): void {
		$table = new Table();
		$this->federationService->method('isNodeFederated')->willReturn(true);
		$this->tableService->method('find')->willReturn($table);
		$this->federationService->expects($this->once())
			->method('updateRow')
			->with($table, 7, [1 => 'value'])
			->willReturn(['id' => 7]);

		$this->assertSame(Http::STATUS_OK, $this->controller->updateRow('tables', 3, '7', [1 => 'value'])->getStatus());
	}

	public function testUpdateRowRejectsAUuidOnAFederatedTable(): void {
		$this->federationService->method('isNodeFederated')->willReturn(true);
		$this->tableService->method('find')->willReturn(new Table());
		$this->federationService->expects($this->never())->method('updateRow');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow('tables', 3, self::UUID, [])->getStatus());
	}

	public function testDeleteRowUsesTheResolvedRowId(): void {
		$this->rowService->method('resolveRowId')->with(self::UUID, null, 5)->willReturn(7);
		$this->rowService->expects($this->once())
			->method('delete')
			->with(7, 5, 'user1', null)
			->willReturn($this->row(7));

		$this->assertSame(Http::STATUS_OK, $this->controller->deleteRow('views', 5, self::UUID)->getStatus());
	}

	/**
	 * @return array<string, array{string, int}>
	 */
	public static function deleteRefusalProvider(): array {
		return [
			'a restricting link' => [RowDeleteRefusedError::REASON_RESTRICTED, Http::STATUS_CONFLICT],
			'a cascade too deep' => [RowDeleteRefusedError::REASON_TOO_DEEP, Http::STATUS_CONFLICT],
			'a cascade without permission' => [RowDeleteRefusedError::REASON_NO_PERMISSION, Http::STATUS_FORBIDDEN],
		];
	}

	/**
	 * @dataProvider deleteRefusalProvider
	 */
	public function testARefusedDeleteKeepsItsMessage(string $reason, int $status): void {
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('delete')->willThrowException(new RowDeleteRefusedError($reason, 'Nothing was deleted, because of "Projects".'));

		$response = $this->controller->deleteRow('tables', 3, '7');

		$this->assertSame($status, $response->getStatus());
		$this->assertSame(['message' => 'Nothing was deleted, because of "Projects".'], $response->getData());
	}

	public function testDeleteRowRejectsAUuidOnAFederatedTable(): void {
		$this->federationService->method('isNodeFederated')->willReturn(true);
		$this->tableService->method('find')->willReturn(new Table());
		$this->federationService->expects($this->never())->method('deleteRow');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->deleteRow('tables', 3, self::UUID)->getStatus());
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
		$this->assertSame(self::UUID, $data['results'][0]['uuid']);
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
					&& $query->filters === [['field' => 'owner', 'operator' => null, 'value' => self::UUID]]),
				3,
				null,
				'user1',
			)
			->willReturn(['rows' => [$this->row(7)], 'total' => 1, 'extendColumnIds' => []]);
		$this->rowObjectSerializer->method('serializeAll')->willReturn([['@self' => ['id' => self::UUID], 'owner' => self::UUID]]);

		$response = $this->controller->getRows('tables', 3, sort: '-owner', filter: ['owner' => self::UUID], shape: $shape);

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

	public function testGetRowInTheObjectShape(): void {
		$row = $this->row(7);
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('findInNode')->willReturn($row);
		$this->rowObjectSerializer->expects($this->once())
			->method('serialize')
			->with($row)
			->willReturn(['@self' => ['id' => self::UUID], 'name' => 'Alice']);

		$response = $this->controller->getRow('tables', 3, self::UUID, 'object');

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

		$this->assertSame([['name' => 'Alice'], ['name' => 'Bob']], $data['results']);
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
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->row(7)], 'total' => 1, 'extendColumnIds' => []]);
		$object = ['@self' => ['id' => self::UUID, 'rowId' => 7, 'updatedBy' => null], 'name' => 'Alice', 'age' => null];
		$this->rowObjectSerializer->method('serialize')->willReturn($object);
		$this->rowObjectSerializer->method('serializeAll')->willReturn([$object]);
		$shaped = ['self' => ['@attributes' => ['id' => self::UUID, 'rowId' => '7']], 'name' => 'Alice', 'age' => ['@attributes' => ['nil' => 'true']]];

		$row = $this->controller->getRow('tables', 3, self::UUID, 'object');
		$rows = $this->controller->getRows('tables', 3, shape: 'object');

		$this->assertSame(Http::STATUS_OK, $row->getStatus());
		$this->assertSame($shaped, $row->getData());
		$this->assertSame(Http::STATUS_OK, $rows->getStatus());
		$this->assertSame([$shaped], $rows->getData()['results']);
		$xml = simplexml_load_string((new V2Response($row, 'xml'))->render());
		$this->assertSame(self::UUID, (string)$xml->data->self['id']);
		$this->assertSame('Alice', (string)$xml->data->name);
		$this->assertSame('true', (string)$xml->data->age['nil']);
	}

	/**
	 * @dataProvider xmlResponseFormat
	 */
	public function testAnObjectShapeWriteIsAnsweredAsXmlForAnXmlResponse(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->expects($this->once())->method('create')->willReturn($this->row(7));
		$this->rowService->expects($this->once())->method('updateSet')->willReturn($this->row(7));
		$this->rowObjectSerializer->method('serialize')->willReturn(['@self' => ['rowId' => 7], 'done' => true]);

		foreach ([
			$this->controller->createRow('tables', 3, ['done' => true], 'object'),
			$this->controller->updateRow('tables', 3, self::UUID, ['done' => true], 'object'),
		] as $response) {
			$this->assertSame(Http::STATUS_OK, $response->getStatus());
			$this->assertSame(['self' => ['@attributes' => ['rowId' => '7']], 'done' => 'true'], $response->getData());
		}
	}

	public function testTheObjectShapeIsNotShapedForXmlInAJsonResponse(): void {
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$object = ['@self' => ['id' => self::UUID, 'updatedBy' => null], 'done' => true, 'age' => null];
		$this->rowObjectSerializer->method('serialize')->willReturn($object);

		$this->assertSame($object, $this->controller->getRow('tables', 3, self::UUID, 'object')->getData());
	}

	/**
	 * @dataProvider xmlResponseFormat
	 */
	public function testTheCellsShapeIsNotShapedForXml(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$this->rowObjectSerializer->expects($this->never())->method('serialize');

		$this->assertSame($this->row(7)->jsonSerialize(), $this->controller->getRow('tables', 3, self::UUID, 'cells')->getData());
	}

	/**
	 * @dataProvider xmlResponseFormat
	 */
	public function testInvalidValuesAreNamedInTheXmlResponse(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('create')->willThrowException(new RowValidationError(['age' => 'Expected a number.', 'first name' => 'There is no column with this technical name.']));
		$this->rowService->method('updateSet')->willThrowException(new RowValidationError(['age' => 'Expected a number.', 'first name' => 'There is no column with this technical name.']));

		foreach ([
			$this->controller->createRow('tables', 3, ['age' => 'many', 'first name' => 'x'], 'object'),
			$this->controller->updateRow('tables', 3, '7', ['age' => 'many', 'first name' => 'x'], 'object'),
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
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('findInNode')->willReturn($this->row(7));
		$this->rowObjectSerializer->expects($this->never())->method('serialize');

		$this->assertSame(self::UUID, $this->controller->getRow('tables', 3, '7')->getData()['uuid']);
		$this->assertSame(self::UUID, $this->controller->getRow('tables', 3, '7', 'cells')->getData()['uuid']);
	}

	public function testUnknownShapeIsABadRequest(): void {
		$this->rowService->expects($this->never())->method('findInNode');
		$this->rowService->expects($this->never())->method('findPage');
		$this->rowService->expects($this->never())->method('create');
		$this->rowService->expects($this->never())->method('updateSet');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRow('tables', 3, '7', 'flat')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, shape: 'flat')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createRow('tables', 3, ['name' => 'x'], 'flat')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow('tables', 3, '7', ['name' => 'x'], 'flat')->getStatus());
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
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('updateSet')->willThrowException(new RowValidationError(['age' => 'Expected a number.']));

		$response = $this->controller->updateRow('tables', 3, '7', ['age' => 'many'], 'object');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => 'The row has 1 invalid value.', 'errors' => ['age' => 'Expected a number.']], $response->getData());
	}

	public function testUpdateRowInTheObjectShape(): void {
		$row = $this->row(7);
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->expects($this->once())
			->method('updateSet')
			->with(7, null, $this->callback(fn ($input): bool => $input instanceof RowObjectInput && $input->values === ['name' => 'Bob']), 'user1', 3)
			->willReturn($row);
		$this->rowObjectSerializer->method('serialize')->willReturn(['name' => 'Bob']);

		$this->assertSame(['name' => 'Bob'], $this->controller->updateRow('tables', 3, self::UUID, ['name' => 'Bob'], 'object')->getData());
	}

	public function testObjectShapeRefusesAList(): void {
		$this->rowService->expects($this->never())->method('create');
		$this->rowService->expects($this->never())->method('updateSet');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createRow('tables', 3, ['a'], 'object')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow('tables', 3, '7', ['a'], 'object')->getStatus());
	}

	public function testObjectShapeRefusesANumericPropertyName(): void {
		$this->rowService->expects($this->never())->method('create');
		$this->rowService->expects($this->never())->method('updateSet');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->createRow('tables', 3, ['0' => 'x', 'name' => 'ok'], 'object')->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow('tables', 3, '7', ['name' => 'ok', '-1' => 'x'], 'object')->getStatus());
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

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateRow($nodeCollection, 3, '7', ['name' => 'Bob'], 'object')->getStatus());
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
		$this->assertSame(Http::STATUS_OK, $this->controller->updateRow($nodeCollection, 3, '7', ['name' => 'Bob'], 'object')->getStatus());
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
				? [['@self' => ['id' => 'target-uuid', 'rowId' => 21], 'name' => 'Bob']]
				: [['@self' => ['id' => self::UUID, 'rowId' => 7], 'title' => 'task', 'owner' => 'target-uuid']],
		);
		$this->rowObjectSerializer->method('serialize')->willReturn(['@self' => ['id' => self::UUID, 'rowId' => 7], 'title' => 'task', 'owner' => 'target-uuid']);
	}

	public function testGetRowExtendsARelationInTheObjectShape(): void {
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('findInNode')->willReturn($this->taskWithOwner());
		$this->expectOwnerTarget();

		$response = $this->controller->getRow('tables', 3, '7', 'object', 'owner');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['@self' => ['id' => 'target-uuid', 'rowId' => 21], 'name' => 'Bob'], $response->getData()['owner']);
		$this->assertSame('task', $response->getData()['title']);
	}

	public function testGetRowExtendsARelationInTheCellsShape(): void {
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('findInNode')->willReturn($this->taskWithOwner());
		$this->expectOwnerTarget();

		$data = $this->controller->getRow('tables', 3, '7', null, 'owner')->getData();

		$this->assertSame(['columnId' => 2, 'value' => ['@self' => ['id' => 'target-uuid', 'rowId' => 21], 'name' => 'Bob']], $data['data'][1]);
		$this->assertSame('Bob', $data['dataByAlias']['owner']['value']['name']);
	}

	/**
	 * @dataProvider xmlResponseFormat
	 */
	public function testAnExtendedRelationIsANestedRowInXml(?string $format): void {
		$this->responseFormat = $format;
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('findInNode')->willReturn($this->taskWithOwner());
		$this->expectOwnerTarget(2);

		foreach ([$this->controller->getRow('tables', 3, '7', 'object', 'owner'), $this->controller->getRow('tables', 3, '7', 'cells', 'owner')] as $index => $response) {
			$xml = simplexml_load_string((new V2Response($response, 'xml'))->render());
			$owner = $index === 0 ? $xml->data->owner : $xml->data->data->element[1]->value;
			$this->assertSame('target-uuid', (string)$owner->self['id'], 'response ' . $index);
			$this->assertSame('21', (string)$owner->self['rowId'], 'response ' . $index);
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
		$this->rowObjectSerializer->method('serializeAll')->willReturn([['@self' => ['id' => self::UUID, 'rowId' => 7], 'title' => 'task', 'owner' => 'target-uuid']]);

		$this->assertSame('target-uuid', $this->controller->getRows('tables', 3, shape: 'object', extend: 'owner')->getData()['results'][0]['owner']);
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
		$this->rowService->method('resolveRowId')->willReturn(7);
		$this->rowService->method('findInNode')->willReturn($this->taskWithOwner());
		$this->rowService->expects($this->never())->method('findReadableRows');

		$response = $this->controller->getRow('tables', 3, '7', 'object', $extend);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame($message, $response->getData()['message']);
	}

	public function testGetRowsRefusesAnExtendWithAnEmptyEntry(): void {
		$this->rowService->expects($this->never())->method('findPage');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->getRows('tables', 3, extend: ',')->getStatus());
	}
}
