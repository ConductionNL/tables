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
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ShareService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ApiColumnsControllerArrayTest extends TestCase {
	private ColumnService&MockObject $columnService;
	private ApiColumnsController $controller;

	protected function setUp(): void {
		$this->columnService = $this->createMock(ColumnService::class);
		$this->controller = new ApiColumnsController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->columnService,
			$this->createMock(IL10N::class),
			'alice',
			$this->createMock(ShareService::class),
		);
	}

	public function testCreatesAnArrayColumnOfTheElementType(): void {
		$this->columnService->expects($this->once())->method('create')
			->with('alice', 3, null, $this->callback(static fn (ColumnDto $dto): bool => $dto->getType() === Column::TYPE_ARRAY
				&& $dto->getSubtype() === 'number'
				&& $dto->getNumberDecimals() === 2
				&& $dto->getFormat() === 'percentage'
				&& $dto->getCustomSettings() === '{"arrayMaxItems":5}'))
			->willReturnCallback(static fn (?string $userId, ?int $tableId, ?int $viewId, ColumnDto $dto): Column => Column::fromDto($dto));

		$response = $this->controller->createArrayColumn(3, 'Scores', 'number', numberDecimals: 2, customSettings: [Column::ARRAY_MAX_ITEMS => 5], valueFormat: 'percentage');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('number', $response->getData()['subtype']);
	}

	/**
	 * @return array<string, array{string, array<string, mixed>, ?int, string}>
	 */
	public static function invalidRequestProvider(): array {
		return [
			'an unknown element type' => ['text-rich', [], null, 'The subtype of an array column is the type of its elements'],
			'a selection element type' => ['selection-multi', [], null, 'The subtype of an array column is the type of its elements'],
			'a limit of zero' => ['text-line', [Column::ARRAY_MAX_ITEMS => 0], null, 'arrayMaxItems must be a whole number from 1 to 1000.'],
			'a limit beyond the cap' => ['text-line', [Column::ARRAY_MAX_ITEMS => 1001], null, 'arrayMaxItems must be a whole number from 1 to 1000.'],
			'a limit with decimals' => ['text-line', [Column::ARRAY_MAX_ITEMS => 2.5], null, 'arrayMaxItems must be a whole number from 1 to 1000.'],
			'decimals for text elements' => ['text-line', [], 2, 'numberDecimals only applies to number elements.'],
		];
	}

	/**
	 * @param array<string, mixed> $customSettings
	 */
	#[DataProvider('invalidRequestProvider')]
	public function testAnInvalidArrayColumnIsABadRequest(string $subtype, array $customSettings, ?int $numberDecimals, string $expectedMessage): void {
		$this->columnService->expects($this->never())->method('create');

		$response = $this->controller->createArrayColumn(3, 'List', $subtype, numberDecimals: $numberDecimals, customSettings: $customSettings);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertStringStartsWith($expectedMessage, $response->getData()['message']);
	}
}
