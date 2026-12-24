<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowCellFile;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use Psr\Log\LoggerInterface;

/**
 * Values of file columns are the id of one node in Files. A user may only put a node in a cell
 * that they can read; the column may limit the accepted content types.
 */
class FileBusiness extends SuperBusiness {
	public const SETTING_ACCEPTED_TYPES = 'acceptedMimeTypes';

	public function __construct(
		LoggerInterface $logger,
		private readonly IRootFolder $rootFolder,
	) {
		parent::__construct($logger);
	}

	/**
	 * @throws BadRequestError when the value is not a node id or the file type is not accepted
	 * @throws PermissionError when the node exists but the user cannot read it
	 * @throws NotFoundError when there is no such node
	 */
	public function validateValue(mixed $value, Column $column, string $userId, int $tableId, ?int $rowId): void {
		$nodeId = RowCellFile::idOf($value);
		if ($nodeId === null) {
			return;
		}
		if ($nodeId === false) {
			throw new BadRequestError('Expected the id of a file.');
		}
		$node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($nodeId);
		if ($node === null) {
			if ($this->rootFolder->getFirstNodeById($nodeId) !== null) {
				throw new PermissionError('The file cannot be read by the current user.');
			}
			throw new NotFoundError('The file does not exist.');
		}
		if (!$node->isReadable()) {
			throw new PermissionError('The file cannot be read by the current user.');
		}
		if (!$this->acceptsType($node, $column)) {
			throw new BadRequestError('The column does not accept files of type ' . $node->getMimetype() . '.');
		}
	}

	public function parseValue($value, Column $column): string|false {
		$nodeId = RowCellFile::idOf($value);
		return json_encode(is_int($nodeId) ? $nodeId : null);
	}

	public function canBeParsed($value, Column $column): bool {
		return RowCellFile::idOf($value) !== false;
	}

	/**
	 * Whether the column's list of accepted content types allows the node. An entry is a full
	 * mime type (application/pdf) or a group (image/*); an empty list accepts every type.
	 */
	private function acceptsType(Node $node, Column $column): bool {
		$accepted = $column->getCustomSettingsArray()[self::SETTING_ACCEPTED_TYPES] ?? [];
		if (!is_array($accepted) || $accepted === []) {
			return true;
		}
		$mimetype = strtolower($node->getMimetype());
		foreach ($accepted as $entry) {
			if (!is_string($entry)) {
				continue;
			}
			$entry = strtolower(trim($entry));
			if ($entry === $mimetype || (str_ends_with($entry, '/*') && str_starts_with($mimetype, substr($entry, 0, -1)))) {
				return true;
			}
		}
		return false;
	}
}
