<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ApiColumnsController;
use OCA\Tables\Db\Column;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ShareService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ApiColumnsControllerUpdateTest extends TestCase {
	private ColumnService&MockObject $service;
	private ApiColumnsController $controller;

	/** @var array<string, mixed> */
	private array $params = [];

	protected function setUp(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(fn (string $key, mixed $default = null): mixed => $this->params[$key] ?? $default);
		$request->method('getParams')->willReturnCallback(fn (): array => $this->params);
		$this->service = $this->createMock(ColumnService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new ApiColumnsController(
			$request,
			$this->createMock(LoggerInterface::class),
			$this->service,
			$l10n,
			'user1',
			$this->createMock(ShareService::class),
		);
	}

	private function column(int $id, string $type): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTableId(3);
		$column->setType($type);
		$column->setTitle('Amount');
		return $column;
	}

	public function testANumberColumnIsUpdatedWithTheNumberFieldsOfTheRequest(): void {
		$this->service->method('find')->with(7)->willReturn($this->column(7, 'number'));
		$this->service->expects($this->once())
			->method('update')
			->with(7, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getTitle() === 'Price'
				&& $dto->getType() === null
				&& $dto->getNumberMin() === 0.0
				&& $dto->getNumberMax() === 100.0
				&& $dto->getNumberDecimals() === 2
				&& $dto->getNumberSuffix() === 'EUR'))
			->willReturn($this->column(7, 'number'));

		$response = $this->controller->updateNumberColumn(7, title: 'Price', numberDecimals: 2, numberSuffix: 'EUR', numberMin: 0.0, numberMax: 100.0);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(7, $response->getData()['id']);
	}

	public function testANumberSettingThatIsNoNumberIsRefused(): void {
		$this->params = ['numberDecimals' => 'abc'];
		$this->service->expects($this->never())->method('update');

		$response = $this->controller->updateNumberColumn(7, numberDecimals: 0);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('numberDecimals must be a number.', $response->getData()['message']);
	}

	public function testATextColumnIsUpdatedWithTheTextFieldsOfTheRequest(): void {
		$this->service->method('find')->with(8)->willReturn($this->column(8, 'text'));
		$this->service->expects($this->once())
			->method('update')
			->with(8, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getTextMaxLength() === 40
				&& $dto->getTextAllowedPattern() === '^[A-Z]+$'
				&& $dto->getTextUnique() === true))
			->willReturn($this->column(8, 'text'));

		$response = $this->controller->updateTextColumn(8, textAllowedPattern: '^[A-Z]+$', textMaxLength: 40, textUnique: true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testASelectionColumnIsUpdatedWithItsOptions(): void {
		$this->service->method('find')->with(9)->willReturn($this->column(9, 'selection'));
		$this->service->expects($this->once())
			->method('update')
			->with(9, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getSelectionOptions() === '[{"id":1,"label":"open"}]'
				&& $dto->getSelectionDefault() === '1'))
			->willReturn($this->column(9, 'selection'));

		$response = $this->controller->updateSelectionColumn(9, selectionOptions: '[{"id":1,"label":"open"}]', selectionDefault: '1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testADatetimeColumnIsUpdatedWithItsDefault(): void {
		$this->service->method('find')->with(10)->willReturn($this->column(10, 'datetime'));
		$this->service->expects($this->once())
			->method('update')
			->with(10, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getDatetimeDefault() === 'today'))
			->willReturn($this->column(10, 'datetime'));

		$this->assertSame(Http::STATUS_OK, $this->controller->updateDatetimeColumn(10, datetimeDefault: 'today')->getStatus());
	}

	public function testAUsergroupColumnIsUpdatedWithWhatItMaySelect(): void {
		$this->service->method('find')->with(11)->willReturn($this->column(11, 'usergroup'));
		$this->service->expects($this->once())
			->method('update')
			->with(11, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getUsergroupSelectGroups() === true
				&& $dto->getUsergroupMultipleItems() === false
				&& $dto->getShowUserStatus() === true))
			->willReturn($this->column(11, 'usergroup'));

		$response = $this->controller->updateUsergroupColumn(11, usergroupMultipleItems: false, usergroupSelectGroups: true, showUserStatus: true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testATagColumnIsUpdatedWithItsTitle(): void {
		$this->service->method('find')->with(12)->willReturn($this->column(12, 'tag'));
		$this->service->expects($this->once())
			->method('update')
			->with(12, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getTitle() === 'Labels'))
			->willReturn($this->column(12, 'tag'));

		$this->assertSame(Http::STATUS_OK, $this->controller->updateTagColumn(12, title: 'Labels')->getStatus());
	}

	public function testAJsonColumnIsUpdatedWithItsSettings(): void {
		$this->service->method('find')->with(13)->willReturn($this->column(13, 'json'));
		$this->service->expects($this->once())
			->method('update')
			->with(13, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getTitle() === 'Payload' && json_decode((string)$dto->getCustomSettings(), true) === ['jsonSchema' => ['type' => 'object']]))
			->willReturn($this->column(13, 'json'));

		$this->assertSame(Http::STATUS_OK, $this->controller->updateJsonColumn(13, title: 'Payload', customSettings: ['jsonSchema' => ['type' => 'object']])->getStatus());
	}

	public function testAFileColumnIsUpdatedWithItsTitle(): void {
		$this->service->method('find')->with(14)->willReturn($this->column(14, 'file'));
		$this->service->expects($this->once())
			->method('update')
			->with(14, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getTitle() === 'Scans'))
			->willReturn($this->column(14, 'file'));

		$this->assertSame(Http::STATUS_OK, $this->controller->updateFileColumn(14, title: 'Scans')->getStatus());
	}

	public function testTheFileRouteRefusesAJsonColumn(): void {
		$this->service->method('find')->with(13)->willReturn($this->column(13, 'json'));
		$this->service->expects($this->never())->method('update');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateFileColumn(13, title: 'Scans')->getStatus());
	}

	public function testTheRouteOfAnotherTypeIsRefusedWithoutAWrite(): void {
		$this->service->method('find')->with(8)->willReturn($this->column(8, 'text'));
		$this->service->expects($this->never())->method('update');

		$response = $this->controller->updateNumberColumn(8, title: 'Price');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testAReaderWhoMayNotUpdateGets403(): void {
		$this->service->method('find')->with(7)->willReturn($this->column(7, 'number'));
		$this->service->method('update')->willThrowException(new PermissionError('update column id = 7 is not allowed.'));

		$response = $this->controller->updateNumberColumn(7, title: 'Price');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testADeleteOfARelationLabelColumnIs409AndDeletesNothing(): void {
		$this->service->method('assertNotARelationLabel')->with(7, $this->anything())->willThrowException(new ConflictError('Column 7 labels the rows of the relation column "Customer".'));
		$this->service->expects($this->never())->method('delete');

		$response = $this->controller->destroy(7);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertStringContainsString('Customer', $response->getData()['message']);
	}

	public function testAFieldTheRequestLeavesOutKeepsItsStoredValue(): void {
		$stored = $this->column(7, 'number');
		$stored->setDescription('Price incl. VAT');
		$stored->setNumberDecimals(2);
		$stored->setNumberSuffix('EUR');
		$stored->setNumberMin(0.0);
		$stored->setCustomSettings('{"width":120}');
		$this->service->method('find')->with(7)->willReturn($stored);
		$this->service->expects($this->once())
			->method('update')
			->with(7, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getTitle() === 'Price 2'
				&& $dto->getDescription() === 'Price incl. VAT'
				&& $dto->getNumberDecimals() === 2
				&& $dto->getNumberSuffix() === 'EUR'
				&& $dto->getNumberMin() === 0.0
				&& $dto->getCustomSettings() === '{"width":120}'))
			->willReturn($stored);

		$response = $this->controller->updateNumberColumn(7, title: 'Price 2');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testASentFieldReplacesTheStoredValue(): void {
		$stored = $this->column(8, 'text');
		$stored->setTextMaxLength(40);
		$stored->setCustomSettings('{"width":120}');
		$this->service->method('find')->with(8)->willReturn($stored);
		$this->service->expects($this->once())
			->method('update')
			->with(8, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getTitle() === 'Amount'
				&& $dto->getTextMaxLength() === 80
				&& $dto->getCustomSettings() === '{"width":200}'))
			->willReturn($stored);

		$this->controller->updateTextColumn(8, textMaxLength: 80, customSettings: ['width' => 200]);
	}

	public function testOnlyTheDefaultOfASelectionKeepsTheStoredOptions(): void {
		$stored = $this->column(9, 'selection');
		$stored->setSelectionOptions('[{"id":1,"label":"open"},{"id":2,"label":"done"}]');
		$stored->setSelectionDefault('1');
		$this->service->method('find')->with(9)->willReturn($stored);
		$this->service->expects($this->once())
			->method('update')
			->with(9, 'user1', $this->callback(static fn (ColumnDto $dto): bool => json_decode((string)$dto->getSelectionOptions(), true) === [['id' => 1, 'label' => 'open'], ['id' => 2, 'label' => 'done']]
				&& $dto->getSelectionDefault() === '2'))
			->willReturn($stored);

		$this->controller->updateSelectionColumn(9, selectionDefault: '2');
	}

	public function testOnlyTheOptionsOfASelectionKeepTheStoredDefault(): void {
		$stored = $this->column(9, 'selection');
		$stored->setSelectionOptions('[{"id":1,"label":"open"}]');
		$stored->setSelectionDefault('1');
		$this->service->method('find')->with(9)->willReturn($stored);
		$this->service->expects($this->once())
			->method('update')
			->with(9, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getSelectionOptions() === '[{"id":1,"label":"opened"}]'
				&& $dto->getSelectionDefault() === '1'))
			->willReturn($stored);

		$this->controller->updateSelectionColumn(9, selectionOptions: '[{"id":1,"label":"opened"}]');
	}

	public function testALimitSentAsNullIsCleared(): void {
		$stored = $this->column(7, 'number');
		$stored->setNumberMin(10.0);
		$stored->setNumberMax(20.0);
		$this->service->method('find')->with(7)->willReturn($stored);
		$this->params = ['numberMin' => null];
		$this->service->expects($this->once())
			->method('update')
			->with(7, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getNumberMin() === null && $dto->getNumberMax() === 20.0))
			->willReturn($stored);

		$this->controller->updateNumberColumn(7, numberMin: null);
	}

	public function testATextLimitSentAsNullIsCleared(): void {
		$stored = $this->column(8, 'text');
		$stored->setTextMaxLength(40);
		$this->service->method('find')->with(8)->willReturn($stored);
		$this->params = ['textMaxLength' => null];
		$this->service->expects($this->once())
			->method('update')
			->with(8, 'user1', $this->callback(static fn (ColumnDto $dto): bool => $dto->getTextMaxLength() === null))
			->willReturn($stored);

		$this->controller->updateTextColumn(8, textMaxLength: null);
	}
}
