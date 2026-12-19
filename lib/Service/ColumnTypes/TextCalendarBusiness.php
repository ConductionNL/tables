<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\CalendarItemService;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * A cell that points at a calendar event or task by its iCalendar UID. The UID is stored as
 * text; title and time are looked up for each reader.
 */
class TextCalendarBusiness extends SuperBusiness {
	public function __construct(
		LoggerInterface $logger,
		private readonly CalendarItemService $calendarItems,
		private readonly IL10N $n,
	) {
		parent::__construct($logger);
	}

	public function parseValue($value, Column $column): string|false {
		if ($value === null || $value === '') {
			return json_encode('');
		}
		return CalendarItemService::isWellFormedUid($value) ? json_encode($value) : json_encode('');
	}

	public function canBeParsed($value, Column $column): bool {
		return $value === null || $value === '' || CalendarItemService::isWellFormedUid($value);
	}

	public function validateValue(mixed $value, Column $column, string $userId, int $tableId, ?int $rowId): void {
		if ($value === null || $value === '') {
			return;
		}
		if (!CalendarItemService::isWellFormedUid($value)) {
			throw new BadRequestError(
				'Column "' . $column->getTitle() . '" expects the UID of a calendar item.',
				translatedMessage: $this->n->t('Column "%s" expects the UID of a calendar item.', [$column->getTitle()]),
			);
		}
		if (!$this->calendarItems->canRead($userId, (string)$value)) {
			throw new BadRequestError(
				'Column "' . $column->getTitle() . '" can only hold a calendar item you can read.',
				translatedMessage: $this->n->t('Column "%s" can only hold a calendar item you can read.', [$column->getTitle()]),
			);
		}
	}
}
