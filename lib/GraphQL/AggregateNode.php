<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\GraphQL;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;

/**
 * A table or view of an application that the user can read, with its slug in the
 * application and the columns the user sees in it.
 */
final class AggregateNode {
	/**
	 * @param Application::NODE_TYPE_TABLE|Application::NODE_TYPE_VIEW $nodeType
	 * @param Column[] $columns
	 */
	public function __construct(
		public readonly int $nodeType,
		public readonly int $nodeId,
		public readonly ?string $slug,
		public readonly string $title,
		public readonly array $columns,
	) {
	}

	public function tableId(): ?int {
		return $this->nodeType === Application::NODE_TYPE_TABLE ? $this->nodeId : null;
	}

	public function viewId(): ?int {
		return $this->nodeType === Application::NODE_TYPE_VIEW ? $this->nodeId : null;
	}
}
