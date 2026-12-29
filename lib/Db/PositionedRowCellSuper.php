<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A cell of a table that also holds the elements of array cells, which keep their order in
 * the position; the position of any other cell is null.
 *
 * @template T of Entity
 * @template-extends RowCellSuper<T>
 * @method getPosition(): ?int
 * @method setPosition(?int $position)
 */
abstract class PositionedRowCellSuper extends RowCellSuper {
	protected ?int $position = null;

	public function __construct() {
		parent::__construct();
		$this->addType('position', 'integer');
	}

	/**
	 * @param float|null|string $value
	 */
	public function jsonSerializePreparation(string|float|null $value, int $valueType = 0): array {
		return parent::jsonSerializePreparation($value, $valueType) + ['position' => $this->position];
	}
}
