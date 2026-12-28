<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use JsonSerializable;
use OCA\Tables\ResponseDefinitions;
use OCP\AppFramework\Db\Entity;

/**
 * One stored edge between two objects, named by type and id the way the server's
 * collaboration resources name them (`tables_row`, `file`, `deck-card`, `mail-message`).
 *
 * @psalm-import-type TablesLink from ResponseDefinitions
 *
 * @method getSourceType(): string
 * @method setSourceType(string $value): void
 * @method getSourceId(): string
 * @method setSourceId(string $value): void
 * @method getSourceHash(): string
 * @method setSourceHash(string $value): void
 * @method getTargetType(): string
 * @method setTargetType(string $value): void
 * @method getTargetId(): string
 * @method setTargetId(string $value): void
 * @method getTargetHash(): string
 * @method setTargetHash(string $value): void
 * @method getLinkType(): string
 * @method setLinkType(string $value): void
 * @method getNote(): ?string
 * @method setNote(?string $value): void
 * @method getSummary(): ?string
 * @method setSummary(?string $value): void
 * @method getCreatedBy(): string
 * @method setCreatedBy(string $value): void
 * @method getCreatedAt(): string
 * @method setCreatedAt(string $value): void
 */
class Link extends Entity implements JsonSerializable {
	/** The object type of a Tables row at either end of a link. */
	public const ROW_OBJECT = 'tables_row';
	/** The object type of a Tables table at either end of a link. */
	public const TABLE_OBJECT = 'tables_table';
	/** The object type of a Tables application at either end of a link. */
	public const APPLICATION_OBJECT = 'tables_application';

	public const TYPE_RELATED = 'related';
	public const TYPE_CORRESPONDENCE = 'correspondence';
	public const TYPE_ATTACHMENT = 'attachment';
	public const TYPE_PARENT = 'parent';
	public const DIRECTION_OUTGOING = 'outgoing';
	public const DIRECTION_INCOMING = 'incoming';
	public const LINK_TYPES = [self::TYPE_RELATED, self::TYPE_CORRESPONDENCE, self::TYPE_ATTACHMENT, self::TYPE_PARENT];

	protected ?string $sourceType = null;
	protected ?string $sourceId = null;
	protected ?string $sourceHash = null;
	protected ?string $targetType = null;
	protected ?string $targetId = null;
	protected ?string $targetHash = null;
	protected ?string $linkType = null;
	protected ?string $note = null;
	protected ?string $summary = null;
	protected ?string $createdBy = null;
	protected ?string $createdAt = null;

	public function __construct() {
		$this->addType('id', 'integer');
	}

	/**
	 * The hash an object is looked up by: its id can be longer than an index allows.
	 */
	public static function objectHash(string $type, string $id): string {
		return sha1($type . "\0" . $id);
	}

	/**
	 * Names both ends of the link and fills their hashes.
	 */
	public function setEnds(string $sourceType, string $sourceId, string $targetType, string $targetId): void {
		$this->setSourceType($sourceType);
		$this->setSourceId($sourceId);
		$this->setSourceHash(self::objectHash($sourceType, $sourceId));
		$this->setTargetType($targetType);
		$this->setTargetId($targetId);
		$this->setTargetHash(self::objectHash($targetType, $targetId));
	}

	/**
	 * The captured title fields of the target, an empty array without any.
	 *
	 * @return array<string, mixed>
	 */
	public function getSummaryArray(): array {
		$summary = json_decode($this->getSummary() ?? '', true);
		return is_array($summary) ? $summary : [];
	}

	/**
	 * The URL that opens the other end for the reader the link was listed
	 * for; null when that reader may not open it. Not stored.
	 */
	private ?string $openUrl = null;

	public function setOpenUrl(?string $openUrl): void {
		$this->openUrl = $openUrl;
	}

	public function getOpenUrl(): ?string {
		return $this->openUrl;
	}

	/**
	 * Whether the link was listed from its source (outgoing) or from its
	 * target (incoming). Not stored.
	 */
	private string $direction = self::DIRECTION_OUTGOING;

	public function setDirection(string $direction): void {
		$this->direction = $direction;
	}

	public function getDirection(): string {
		return $this->direction;
	}

	/**
	 * The link as the API returns it; the lookup hashes stay internal.
	 *
	 * @psalm-return TablesLink
	 */
	public function jsonSerialize(): array {
		$summary = $this->getSummaryArray();
		return [
			'id' => $this->id,
			'sourceType' => $this->sourceType ?? '',
			'sourceId' => $this->sourceId ?? '',
			'targetType' => $this->targetType ?? '',
			'targetId' => $this->targetId ?? '',
			'linkType' => $this->linkType ?? '',
			'note' => $this->note,
			'summary' => $summary === [] ? new \stdClass() : $summary,
			'url' => $this->openUrl,
			'direction' => $this->direction,
			'createdBy' => $this->createdBy ?? '',
			'createdAt' => $this->createdAt ?? '',
		];
	}
}
