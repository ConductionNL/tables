<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ValueObject;

/**
 * A share to create. A permission flag the request did not send is null and reads as false.
 */
class ShareCreate {
	public function __construct(
		private readonly int $nodeId,
		private readonly string $nodeType,
		private readonly string $receiver,
		private readonly string $receiverType,
		private readonly ?bool $permissionRead,
		private readonly ?bool $permissionCreate,
		private readonly ?bool $permissionUpdate,
		private readonly ?bool $permissionDelete,
		private readonly ?bool $permissionManage,
		private readonly int $displayMode,
		private readonly ?string $password = null,
		private ?ShareToken $shareToken = null,
	) {
	}

	public function getNodeId(): int {
		return $this->nodeId;
	}

	public function getNodeType(): string {
		return $this->nodeType;
	}

	public function getReceiver(): string {
		return $this->receiver;
	}

	public function getReceiverType(): string {
		return $this->receiverType;
	}

	public function getPermissionRead(): bool {
		return $this->permissionRead ?? false;
	}

	public function getPermissionCreate(): bool {
		return $this->permissionCreate ?? false;
	}

	public function getPermissionUpdate(): bool {
		return $this->permissionUpdate ?? false;
	}

	public function getPermissionDelete(): bool {
		return $this->permissionDelete ?? false;
	}

	/**
	 * Whether the request sent any of the four data flags (read, create, update, delete)
	 */
	public function hasDataPermissionFlags(): bool {
		return $this->permissionRead !== null
			|| $this->permissionCreate !== null
			|| $this->permissionUpdate !== null
			|| $this->permissionDelete !== null;
	}

	public function getPermissionManage(): bool {
		return $this->permissionManage ?? false;
	}

	public function getDisplayMode(): int {
		return $this->displayMode;
	}

	public function getPassword(): ?string {
		return $this->password;
	}

	public function getShareToken(): ?ShareToken {
		return $this->shareToken;
	}

	public function setShareToken(ShareToken $token): void {
		$this->shareToken = $token;
	}
}
