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
use OCA\Tables\Service\ContactService;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * A cell that points at a contact by its vCard UID. The UID is stored as text; the name is
 * looked up for each reader.
 */
class TextContactBusiness extends SuperBusiness {
	public function __construct(
		LoggerInterface $logger,
		private readonly ContactService $contacts,
		private readonly IL10N $n,
	) {
		parent::__construct($logger);
	}

	public function parseValue($value, Column $column): string|false {
		$value = UidHelper::of($value);
		if ($value === null || $value === '') {
			return json_encode('');
		}
		return ContactService::isWellFormedUid($value) ? json_encode($value) : json_encode('');
	}

	public function canBeParsed($value, Column $column): bool {
		$value = UidHelper::of($value);
		return $value === null || $value === '' || ContactService::isWellFormedUid($value);
	}

	public function validateValue(mixed $value, Column $column, string $userId, int $tableId, ?int $rowId): void {
		$value = UidHelper::of($value);
		if ($value === null || $value === '') {
			return;
		}
		if (!ContactService::isWellFormedUid($value)) {
			throw new BadRequestError(
				'The value of column "' . $column->getTitle() . '" must be a UID of at most ' . ContactService::MAX_UID_LENGTH . ' characters.',
				translatedMessage: $this->n->t('The value of column "%1$s" must be a UID of at most %2$d characters.', [$column->getTitle(), ContactService::MAX_UID_LENGTH]),
			);
		}
		if (!$this->contacts->find($userId, (string)$value)['available']) {
			throw new BadRequestError(
				'Column "' . $column->getTitle() . '" can only hold a contact you can read.',
				translatedMessage: $this->n->t('Column "%s" can only hold a contact you can read.', [$column->getTitle()]),
			);
		}
	}
}
