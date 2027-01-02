<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use Psr\Log\LoggerInterface;

class ColumnMapperRelationLabelTest extends DatabaseTestCase {
	private ColumnMapper $mapper;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new ColumnMapper($this->connectionAdapter, $this->createMock(LoggerInterface::class));
	}

	private function relationLabelledBy(int $tableId, string $title, mixed $labelColumn): int {
		return $this->createTestColumn($tableId, [
			'title' => $title,
			'type' => 'relation',
			'custom_settings' => json_encode(['relationType' => 'table', 'targetId' => 1, 'labelColumn' => $labelColumn]),
		])['id'];
	}

	public function testOnlyTheRelationsLabelledByTheColumnAreFound(): void {
		$people = $this->createTestTable(['title' => 'People'])['id'];
		$orders = $this->createTestTable(['title' => 'Orders'])['id'];
		$name = $this->createTestColumn($people, ['title' => 'Name'])['id'];
		$email = $this->createTestColumn($people, ['title' => 'Email'])['id'];
		$byName = $this->relationLabelledBy($orders, 'Customer', $name);
		$byNameAsString = $this->relationLabelledBy($orders, 'Contact', (string)$name);
		$this->relationLabelledBy($orders, 'Supplier', $email);
		$this->createTestColumn($orders, ['title' => 'Note', 'custom_settings' => json_encode(['labelColumn' => $name])]);

		$found = array_map(static fn (Column $column): int => $column->getId(), $this->mapper->findRelationsLabelledBy($name));
		sort($found);

		$this->assertSame([$byName, $byNameAsString], $found);
		$this->assertSame([], $this->mapper->findRelationsLabelledBy($this->createTestColumn($people, ['title' => 'Unused'])['id']));
	}
}
