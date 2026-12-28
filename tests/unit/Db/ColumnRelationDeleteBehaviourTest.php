<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use PHPUnit\Framework\TestCase;

class ColumnRelationDeleteBehaviourTest extends TestCase {
	public function testARelationUnlinksBothWaysWithoutTheSettings(): void {
		$column = $this->relation([]);

		$this->assertSame(Column::RELATION_DELETE_UNLINK, $column->getRelationDeleteBehaviour(Column::RELATION_ON_DELETE));
		$this->assertSame(Column::RELATION_DELETE_UNLINK, $column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE));
	}

	public function testEachSideHasItsOwnBehaviour(): void {
		$column = $this->relation([Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_ON_TARGET_DELETE => 'restrict']);

		$this->assertSame(Column::RELATION_DELETE_CASCADE, $column->getRelationDeleteBehaviour(Column::RELATION_ON_DELETE));
		$this->assertSame(Column::RELATION_DELETE_RESTRICT, $column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE));
	}

	public function testAnUnknownStoredBehaviourUnlinks(): void {
		$column = $this->relation([Column::RELATION_ON_DELETE => 'trash', Column::RELATION_ON_TARGET_DELETE => null]);

		$this->assertSame(Column::RELATION_DELETE_UNLINK, $column->getRelationDeleteBehaviour(Column::RELATION_ON_DELETE));
		$this->assertSame(Column::RELATION_DELETE_UNLINK, $column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE));
	}

	private function relation(array $settings): Column {
		$column = new Column();
		$column->setId(8);
		$column->setType(Column::TYPE_RELATION);
		$column->setCustomSettings(json_encode([Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => 40] + $settings));
		return $column;
	}
}
