<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\JsonSchema;

use OCA\Tables\Formats\PackFormat;

/**
 * A JSON Schema read as a table: its columns in the shape ColumnService::importColumn() takes, the
 * format definitions the schema carries for them, and the uuid of the table it was exported from.
 *
 * A nested object or list of objects is a relation column to a child table, which is read the
 * same way. The format definitions include those of the child tables.
 */
final class ParsedTableSchema {
	/**
	 * @param list<array<string, mixed>> $columns
	 * @param array<string, PackFormat> $formatDefinitions by technical name
	 * @param array<string, ParsedTableSchema> $children the child tables, by technical name of the relation column to them
	 * @param ?string $labelColumn the technical name of the column a relation to this child table shows
	 * @param bool $hasTitle whether the schema gives the title; a table it is imported into keeps its own otherwise, and a new child table gets one from its parent
	 * @param bool $hasDescription whether the schema gives the description, which a table it is imported into otherwise keeps
	 * @param list<string> $warnings what reading the schema changed, such as a column name a table cannot have, naming the property by its path
	 */
	public function __construct(
		public readonly string $title,
		public readonly string $description,
		public readonly ?string $emoji,
		public readonly array $columns,
		public readonly array $formatDefinitions,
		public readonly ?string $uuid = null,
		public readonly array $children = [],
		public readonly ?string $labelColumn = null,
		public readonly bool $hasTitle = true,
		public readonly bool $hasDescription = true,
		public readonly array $warnings = [],
	) {
	}
}
