<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\ColumnTypes\RelationBusiness;
use OCA\Tables\Service\RelationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RelationBusinessTest extends TestCase {
	private RelationBusiness $business;

	protected function setUp(): void {
		$relationService = $this->createMock(RelationService::class);
		$relationService->method('getRelationData')->willReturn([
			101 => ['id' => 101, 'label' => 'Alpha'],
			102 => ['id' => 102, 'label' => 'Beta'],
			103 => ['id' => 103, 'label' => 'Gamma'],
		]);
		$this->business = new RelationBusiness($this->createMock(LoggerInterface::class), $relationService);
	}

	public function testASingleRelationIsParsedAsBefore(): void {
		$column = $this->relation(false);

		$this->assertSame('101', $this->business->parseValue('Alpha', $column));
		$this->assertSame('"102"', $this->business->parseValue('102', $column));
		$this->assertSame('', $this->business->parseValue('Delta', $column));
		$this->assertFalse($this->business->canBeParsed([101], $column));
	}

	public function testTargetsAreParsedInTheirOrderByLabelOrRowId(): void {
		$column = $this->relation(true);

		$this->assertTrue($this->business->canBeParsed([103, 'Alpha', '102'], $column));
		$this->assertSame('[103,101,102]', $this->business->parseValue([103, 'Alpha', '102'], $column));
		$this->assertSame('[]', $this->business->parseValue([], $column));
		$this->assertSame('[]', $this->business->parseValue(null, $column));
	}

	public function testAListWithAnUnknownTargetCannotBeParsed(): void {
		$column = $this->relation(true);

		$this->assertFalse($this->business->canBeParsed([101, 999], $column));
		$this->assertFalse($this->business->canBeParsed(101, $column));
		$this->assertFalse($this->business->canBeParsed(['a' => 101], $column));
	}

	public function testAValidListOfTargetsIsAccepted(): void {
		$this->business->validateValue([102, 'Alpha'], $this->relation(true), 'alice', 1, null);
		$this->business->validateValue([], $this->relation(true), 'alice', 1, null);
		$this->business->validateValue(null, $this->relation(true), 'alice', 1, null);
		$this->addToAssertionCount(1);
	}

	/**
	 * @return array<string, array{mixed, string}>
	 */
	public static function invalidTargetsProvider(): array {
		return [
			'no list' => [101, 'parents takes a list of targets.'],
			'an object' => [['first' => 101], 'parents takes a list of targets.'],
			'an unknown target' => [[101, 999], 'parents[1]: Relation value does not exist in the target table/view'],
			'a target that is no row id or label' => [[101, [102]], 'parents[1]: Relation value does not exist in the target table/view'],
			'a duplicate by row id' => [[101, 102, 101], 'parents[2]: The target is already in the list.'],
			'a duplicate by label' => [[101, 'Alpha'], 'parents[1]: The target is already in the list.'],
		];
	}

	#[DataProvider('invalidTargetsProvider')]
	public function testAnInvalidListOfTargetsIsABadRequest(mixed $value, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);

		$this->business->validateValue($value, $this->relation(true), 'alice', 1, null);
	}

	public function testARelationHoldsAtMostTheMaximumNumberOfTargets(): void {
		$relationService = $this->createMock(RelationService::class);
		$relationData = [];
		foreach (range(1, Column::ARRAY_DEFAULT_MAX_ITEMS + 1) as $rowId) {
			$relationData[$rowId] = ['id' => $rowId, 'label' => 'Row ' . $rowId];
		}
		$relationService->method('getRelationData')->willReturn($relationData);
		$business = new RelationBusiness($this->createMock(LoggerInterface::class), $relationService);

		$business->validateValue(range(1, Column::ARRAY_DEFAULT_MAX_ITEMS), $this->relation(true), 'alice', 1, null);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('parents can hold at most 100 targets.');
		$business->validateValue(range(1, Column::ARRAY_DEFAULT_MAX_ITEMS + 1), $this->relation(true), 'alice', 1, null);
	}

	public function testAnImportedListIsAJsonListOrOneTarget(): void {
		$column = $this->relation(true);

		$this->assertTrue($this->business->canBeParsedDisplayValue('["Beta", 101]', $column));
		$this->assertSame('[102,101]', $this->business->parseDisplayValue('["Beta", 101]', $column));
		$this->assertSame('[103]', $this->business->parseDisplayValue('Gamma', $column));
		$this->assertSame('[]', $this->business->parseDisplayValue('', $column));
		$this->assertFalse($this->business->canBeParsedDisplayValue('["Delta"]', $column));
	}

	private function relation(bool $multiple): Column {
		$column = new Column();
		$column->setId(8);
		$column->setTechnicalName('parents');
		$column->setType(Column::TYPE_RELATION);
		$column->setCustomSettings(json_encode([Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => 40, Column::RELATION_LABEL_COLUMN => 41] + ($multiple ? [Column::RELATION_MULTIPLE_ITEMS => true] : [])));
		return $column;
	}
}
