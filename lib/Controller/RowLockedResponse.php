<?php

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\Errors\RowLockedError;
use OCA\Tables\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;

/**
 * The 423 answer on a row another user holds the lock of, shared by api/1 and api/2.
 *
 * @psalm-import-type TablesRowLock from ResponseDefinitions
 */
trait RowLockedResponse {
	/**
	 * @return DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesRowLock}, array{}>
	 */
	protected function rowLockedResponse(RowLockedError $e, IL10N $l10n): DataResponse {
		$this->logger->info('A locked row was encountered: ' . $e->getMessage(), ['exception' => $e]);
		return new DataResponse([
			'message' => $l10n->t('The row is locked by %s.', [$e->lock->getUserId()]),
			'lock' => $e->lock->jsonSerialize(),
		], Http::STATUS_LOCKED);
	}
}
