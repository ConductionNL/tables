<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\Link;
use OCA\Tables\Db\LinkMapper;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Link\LinkTargets;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;

/**
 * Links between a row and an object of another app. Reading the links of a
 * row needs read access to its rows, adding or removing one needs update access.
 */
class LinkService {
	public const ROW_TYPE = Link::ROW_OBJECT;
	public const MAX_NOTE_LENGTH = 1000;

	public function __construct(
		private LinkMapper $linkMapper,
		private Row2Mapper $rowMapper,
		private PermissionsService $permissionsService,
		private ITimeFactory $timeFactory,
		private LinkTargets $linkTargets,
	) {
	}

	/**
	 * The links of a row from both ends: the ones it starts, and the ones that
	 * point at it from an object this reader may open.
	 *
	 * @return Link[]
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function findForRow(int $rowId, string $userId): array {
		$tableId = $this->tableIdOfRow($rowId);
		if (!$this->permissionsService->canReadRowsByElementId($tableId, 'table', $userId)) {
			throw new PermissionError('Cannot read the links of row ' . $rowId);
		}
		try {
			$outgoing = $this->linkMapper->findBySource(self::ROW_TYPE, (string)$rowId);
			$incoming = $this->linkMapper->findByTarget(self::ROW_TYPE, (string)$rowId);
		} catch (Exception $e) {
			throw new InternalError($e->getMessage());
		}
		// Every reader of the row sees each of its own links with the summary;
		// the URL only when this reader may open the other end.
		$links = [];
		foreach ($outgoing as $link) {
			$link->setDirection(Link::DIRECTION_OUTGOING);
			$link->setOpenUrl($this->linkTargets->openUrl((string)$link->getTargetType(), (string)$link->getTargetId(), $userId));
			$links[] = $link;
		}
		// A link made from another object carries the summary of this row, not
		// of the object it starts at, so it is listed only to a reader who may
		// open that object; for anyone else it stays hidden, in the count too.
		foreach ($incoming as $link) {
			if ($link->getSourceType() === self::ROW_TYPE && $link->getSourceId() === (string)$rowId) {
				continue;
			}
			$url = $this->linkTargets->openUrl((string)$link->getSourceType(), (string)$link->getSourceId(), $userId);
			if ($url === null) {
				continue;
			}
			$link->setDirection(Link::DIRECTION_INCOMING);
			$link->setOpenUrl($url);
			$links[] = $link;
		}
		return $links;
	}

	/**
	 * The links that point at an object from the rows this user may open, so
	 * the object's own app can show which rows it belongs with. For a kind
	 * Tables knows, the user must be able to open the object itself.
	 *
	 * @return Link[]
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws InternalError
	 */
	public function findToObject(string $type, string $id, string $userId): array {
		if ($type === '' || $id === '') {
			throw new BadRequestError('An object needs a type and id');
		}
		if (!$this->linkTargets->mayLink($type, $id, $userId)) {
			throw new NotFoundError('The object does not exist or cannot be opened');
		}
		try {
			$incoming = $this->linkMapper->findByTarget($type, $id);
		} catch (Exception $e) {
			throw new InternalError($e->getMessage());
		}
		$links = [];
		foreach ($incoming as $link) {
			if ($link->getSourceType() !== self::ROW_TYPE) {
				continue;
			}
			$url = $this->linkTargets->openUrl(self::ROW_TYPE, (string)$link->getSourceId(), $userId);
			if ($url === null) {
				continue;
			}
			$link->setDirection(Link::DIRECTION_INCOMING);
			$link->setOpenUrl($url);
			$links[] = $link;
		}
		return $links;
	}

	/**
	 * The number of links of a row, counted from the same list a reader gets,
	 * so a link the list leaves out is never counted.
	 *
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function countForRow(int $rowId, string $userId): int {
		return count($this->findForRow($rowId, $userId));
	}

	/**
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function createForRow(int $rowId, string $targetType, string $targetId, string $linkType, ?string $note, string $userId): Link {
		if ($targetType === '' || $targetId === '') {
			throw new BadRequestError('A link needs a target type and id');
		}
		if (!in_array($linkType, Link::LINK_TYPES, true)) {
			throw new BadRequestError('Unknown link type ' . $linkType);
		}
		if ($note !== null && mb_strlen($note) > self::MAX_NOTE_LENGTH) {
			throw new BadRequestError('The note is longer than ' . self::MAX_NOTE_LENGTH . ' characters');
		}
		$this->assertCanUpdateRow($rowId, $userId);
		if (!$this->linkTargets->mayLink($targetType, $targetId, $userId)) {
			throw new NotFoundError('The object to link does not exist or cannot be opened');
		}

		$link = new Link();
		$link->setEnds(self::ROW_TYPE, (string)$rowId, $targetType, $targetId);
		$link->setLinkType($linkType);
		$link->setNote($note);
		$summary = $this->linkTargets->summary($targetType, $targetId, $userId);
		$link->setSummary($summary === [] ? null : json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
		$link->setCreatedBy($userId);
		$link->setCreatedAt($this->timeFactory->now()->format('Y-m-d H:i:s'));
		try {
			$link = $this->linkMapper->insert($link);
		} catch (Exception $e) {
			if ($e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new BadRequestError('This object is already linked to the row as ' . $linkType);
			}
			throw new InternalError($e->getMessage());
		}
		$link->setOpenUrl($this->linkTargets->openUrl($targetType, $targetId, $userId));
		return $link;
	}

	/**
	 * Links a row to the object a URL of this instance opens, as the Smart
	 * Picker hands it over.
	 *
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function createForRowFromUrl(int $rowId, string $url, string $linkType, ?string $note, string $userId): Link {
		$object = $this->linkTargets->fromUrl(trim($url));
		if ($object === null) {
			throw new BadRequestError('The URL does not name an object Tables can link');
		}
		return $this->createForRow($rowId, $object[0], $object[1], $linkType, $note, $userId);
	}

	/**
	 * Removes one link of a row.
	 *
	 * A route that names the row passes it as $rowId: a link of another row is then
	 * not found, so a node route cannot reach links of rows outside the node.
	 *
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function delete(int $linkId, string $userId, ?int $rowId = null): Link {
		$link = $this->rowLink($linkId, $rowId);
		$this->assertCanUpdateRow((int)$link->getSourceId(), $userId);
		try {
			return $this->linkMapper->delete($link);
		} catch (Exception $e) {
			throw new InternalError($e->getMessage());
		}
	}

	/**
	 * Changes the note of one link of a row; null or an empty note removes it.
	 *
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function changeNote(int $linkId, ?string $note, string $userId, ?int $rowId = null): Link {
		if ($note !== null && mb_strlen($note) > self::MAX_NOTE_LENGTH) {
			throw new BadRequestError('The note is longer than ' . self::MAX_NOTE_LENGTH . ' characters');
		}
		$link = $this->rowLink($linkId, $rowId);
		$this->assertCanUpdateRow((int)$link->getSourceId(), $userId);
		$link->setNote($note === '' ? null : $note);
		try {
			return $this->linkMapper->update($link);
		} catch (Exception $e) {
			throw new InternalError($e->getMessage());
		}
	}

	/**
	 * The link with this id that starts at a row, and at the named row when one is given.
	 *
	 * @throws NotFoundError
	 * @throws InternalError
	 */
	private function rowLink(int $linkId, ?int $rowId): Link {
		try {
			$link = $this->linkMapper->find($linkId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('Link ' . $linkId . ' does not exist');
		} catch (Exception $e) {
			throw new InternalError($e->getMessage());
		}
		if ($link->getSourceType() !== self::ROW_TYPE) {
			throw new NotFoundError('Link ' . $linkId . ' does not start at a row');
		}
		if ($rowId !== null && $link->getSourceId() !== (string)$rowId) {
			throw new NotFoundError('Link ' . $linkId . ' does not belong to row ' . $rowId);
		}
		return $link;
	}

	/**
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function assertCanUpdateRow(int $rowId, string $userId): void {
		$tableId = $this->tableIdOfRow($rowId);
		if (!$this->permissionsService->canUpdateRowsByTableId($tableId, $userId)) {
			throw new PermissionError('Cannot change the links of row ' . $rowId);
		}
	}

	/**
	 * @throws NotFoundError
	 */
	private function tableIdOfRow(int $rowId): int {
		try {
			$tableId = $this->rowMapper->getTableIdForRow($rowId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			$tableId = null;
		}
		if ($tableId === null) {
			throw new NotFoundError('Row ' . $rowId . ' does not exist');
		}
		return $tableId;
	}
}
