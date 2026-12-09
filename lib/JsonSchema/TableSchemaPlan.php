<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\JsonSchema;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Table;

/**
 * What importing a schema into a table changes: its columns, the child tables its relation columns
 * already point at, and the child tables to create.
 *
 * @psalm-type ColumnChanges = array{
 *     add: list<array<string, mixed>>,
 *     modify: list<array{name: string, column: Column, to: array<string, mixed>, changes: array<string, array{from: mixed, to: mixed}>}>,
 *     remove: list<Column>,
 *     matched: array<string, Column>,
 *     warnings: list<string>,
 * }
 */
final class TableSchemaPlan {
	/**
	 * @param string $path the technical names of the relation columns that lead to the table, joined by dots; empty for the imported table
	 * @param ColumnChanges $changes the columns to add, change and remove; matched holds the existing column of each property, by technical name
	 * @param array<string, TableSchemaPlan> $children the plans of the child tables of matched relation columns, by technical name
	 * @param array<string, array{child: ParsedTableSchema, column: ?Column}> $create the child tables to create, by technical name, with the existing relation column to point at them
	 */
	public function __construct(
		public readonly Table $table,
		public readonly ParsedTableSchema $parsed,
		public readonly string $path,
		public readonly array $changes,
		public readonly array $children,
		public readonly array $create,
	) {
	}

	/**
	 * Whether the table itself changes: its title, description, emoji or columns, or a child table
	 * it gets. An absent emoji keeps the one the table has.
	 */
	public function changesTable(): bool {
		return $this->table->getTitle() !== $this->title()
			|| (string)$this->table->getDescription() !== $this->description()
			|| ($this->parsed->emoji !== null && $this->parsed->emoji !== $this->table->getEmoji())
			|| $this->changes['add'] !== [] || $this->changes['modify'] !== [] || $this->changes['remove'] !== []
			|| $this->create !== [];
	}

	/**
	 * The title the table gets: the one of the schema, else the one it has.
	 */
	public function title(): string {
		return $this->parsed->hasTitle ? $this->parsed->title : $this->table->getTitle();
	}

	/**
	 * The description the table gets: the one of the schema, else the one it has.
	 */
	public function description(): string {
		return $this->parsed->hasDescription ? $this->parsed->description : (string)$this->table->getDescription();
	}

	/**
	 * Whether the table or any of its child tables changes.
	 */
	public function hasChanges(): bool {
		if ($this->changesTable()) {
			return true;
		}
		foreach ($this->children as $child) {
			if ($child->hasChanges()) {
				return true;
			}
		}
		return false;
	}

	public static function pathOf(string $tablePath, string $technicalName): string {
		return $tablePath === '' ? $technicalName : $tablePath . '.' . $technicalName;
	}
}
