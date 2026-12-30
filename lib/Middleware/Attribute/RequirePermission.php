<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Middleware\Attribute;

use Attribute;

/**
 * A permission the user needs on a node before the controller method runs. The type of
 * the node is either fixed by `type`, a node type constant or `'context'` for an
 * application, or read from the request parameter named by `typeParam`, with `typeDefault`
 * when the request leaves that parameter out.
 */
#[Attribute(Attribute::TARGET_METHOD)]
class RequirePermission {
	/**
	 * @param int|'context'|'column'|null $type a fixed node type, which the request cannot change; a column is checked as its table
	 */
	public function __construct(
		protected int $permission,
		protected int|string|null $type = null,
		protected string $typeParam = 'nodeType',
		protected string $idParam = 'nodeId',
		protected ?string $typeDefault = null,
	) {
	}

	public function getPermission(): int {
		return $this->permission;
	}

	public function getTypeParam(): string {
		return $this->typeParam;
	}

	public function getTypeDefault(): ?string {
		return $this->typeDefault;
	}

	public function getIdParam(): string {
		return $this->idParam;
	}

	/**
	 * @return int|'context'|'column'|null
	 */
	public function getType(): int|string|null {
		return $this->type;
	}
}
