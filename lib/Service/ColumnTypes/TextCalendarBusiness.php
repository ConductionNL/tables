<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\UidHelper;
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
		$value = UidHelper::of($value);
		if ($value === null || $value === '') {
			return json_encode('');
		}
		return CalendarItemService::isWellFormedUid($value) ? json_encode($value) : json_encode('');
	}

	public function canBeParsed($value, Column $column): bool {
		$value = UidHelper::of($value);
		return $value === null || $value === '' || CalendarItemService::isWellFormedUid($value);
	}

	public function validateValue(mixed $value, Column $column, string $userId, int $tableId, ?int $rowId): void {
		$value = UidHelper::of($value);
		if ($value === null || $value === '') {
			return;
		}
		if (!CalendarItemService::isWellFormedUid($value)) {
			throw new BadRequestError(
				'The value of column "' . $column->getTitle() . '" must be a UID of at most ' . CalendarItemService::MAX_UID_LENGTH . ' characters.',
				translatedMessage: $this->n->t('The value of column "%1$s" must be a UID of at most %2$d characters.', [$column->getTitle(), CalendarItemService::MAX_UID_LENGTH]),
			);
		}
		$item = $this->calendarItems->find($userId, (string)$value);
		if (!$item['available']) {
			throw new BadRequestError(
				'Column "' . $column->getTitle() . '" can only hold a calendar item you can read.',
				translatedMessage: $this->n->t('Column "%s" can only hold a calendar item you can read.', [$column->getTitle()]),
			);
		}
		$kinds = CalendarItemService::acceptedKinds($column->getCustomSettingsArray());
		if (!in_array($item['type'], $kinds, true)) {
			throw $kinds === [CalendarItemService::KIND_TASK]
				? new BadRequestError(
					'Column "' . $column->getTitle() . '" only holds tasks.',
					translatedMessage: $this->n->t('Column "%s" only holds tasks.', [$column->getTitle()]),
				)
				: new BadRequestError(
					'Column "' . $column->getTitle() . '" only holds events.',
					translatedMessage: $this->n->t('Column "%s" only holds events.', [$column->getTitle()]),
				);
		}
	}
}
