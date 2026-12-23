<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use PHPUnit\Framework\TestCase;

class ColumnMultiRelationTest extends TestCase {
	public function testARelationHoldsOneTargetWithoutTheSetting(): void {
		$column = $this->relation([]);

		$this->assertFalse($column->isMultiRelation());
		$this->assertFalse($column->holdsList());
	}

	public function testARelationWithTheSettingHoldsAList(): void {
		$column = $this->relation([Column::RELATION_MULTIPLE_ITEMS => true]);

		$this->assertTrue($column->isMultiRelation());
		$this->assertTrue($column->holdsList());
		$this->assertSame(Column::ARRAY_DEFAULT_MAX_ITEMS, $column->getArrayMaxItems());
	}

	public function testOnlyTrueMakesAList(): void {
		$this->assertFalse($this->relation([Column::RELATION_MULTIPLE_ITEMS => 'true'])->isMultiRelation());
		$this->assertFalse($this->relation([Column::RELATION_MULTIPLE_ITEMS => false])->isMultiRelation());
	}

	public function testOnlyARelationHoldsSeveralTargets(): void {
		$column = $this->relation([Column::RELATION_MULTIPLE_ITEMS => true]);
		$column->setType(Column::TYPE_TEXT);

		$this->assertFalse($column->isMultiRelation());
	}

	public function testTheElementOfAListOfTargetsIsTheRelationWithOneTarget(): void {
		$column = $this->relation([Column::RELATION_MULTIPLE_ITEMS => true]);

		$element = $column->getElementColumn();

		$this->assertSame(Column::TYPE_RELATION, $element->getType());
		$this->assertSame(8, $element->getId());
		$this->assertFalse($element->isMultiRelation());
		$this->assertSame([Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => 40], $element->getCustomSettingsArray());
		$this->assertTrue($column->isMultiRelation(), 'the column itself is unchanged');
	}

	private function relation(array $settings): Column {
		$column = new Column();
		$column->setId(8);
		$column->setType(Column::TYPE_RELATION);
		$column->setCustomSettings(json_encode([Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => 40] + $settings));
		return $column;
	}
}
