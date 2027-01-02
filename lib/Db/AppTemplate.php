<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\AppFramework\Db\Entity;

/**
 * An application saved as a template: its manifest, with name, owner and creation time
 * kept beside it for listing.
 *
 * @method string getName()
 * @method void setName(string $name)
 * @method string getOwnerId()
 * @method void setOwnerId(string $ownerId)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method bool getInstanceWide()
 * @method void setInstanceWide(bool $instanceWide)
 * @method string getManifest()
 * @method void setManifest(string $manifest)
 */
class AppTemplate extends Entity implements \JsonSerializable {
	protected ?string $name = null;
	protected ?string $ownerId = null;
	protected ?int $createdAt = null;
	protected ?bool $instanceWide = false;
	protected ?string $manifest = null;

	public function __construct() {
		$this->addType('createdAt', 'integer');
		$this->addType('instanceWide', 'boolean');
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getManifestArray(): array {
		$manifest = json_decode((string)$this->manifest, true);
		return is_array($manifest) ? $manifest : [];
	}

	/**
	 * @param array<string, mixed> $manifest
	 */
	public function setManifestArray(array $manifest): void {
		$this->setManifest(json_encode($manifest, JSON_THROW_ON_ERROR));
	}

	/**
	 * The template as listed: without its manifest, with whether it copies rows.
	 *
	 * @return array{id: int, name: string, ownerId: string, createdAt: int, instanceWide: bool, hasRows: bool}
	 */
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'name' => (string)$this->getName(),
			'ownerId' => (string)$this->getOwnerId(),
			'createdAt' => (int)$this->getCreatedAt(),
			'instanceWide' => (bool)$this->getInstanceWide(),
			'hasRows' => $this->hasRows(),
		];
	}

	/**
	 * The manifest an application is created from. An instance-wide template keeps the rows
	 * of its owner stored but never hands them out.
	 *
	 * @return array<string, mixed>
	 */
	public function getHandedOutManifest(): array {
		$manifest = $this->getManifestArray();
		if ($this->getInstanceWide()) {
			unset($manifest['rows']);
		}
		return $manifest;
	}

	/**
	 * Whether the template copies rows into an application created from it.
	 */
	public function hasRows(): bool {
		$rows = $this->getHandedOutManifest()['rows'] ?? [];
		return is_array($rows) && array_filter($rows) !== [];
	}
}
