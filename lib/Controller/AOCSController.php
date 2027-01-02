<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use Exception;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowLockedError;
use OCA\Tables\Errors\RowValidationError;
use OCA\Tables\ResponseDefinitions;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesRowValidationError from ResponseDefinitions
 * @psalm-import-type TablesRowLock from ResponseDefinitions
 * @psalm-import-type TablesPublicRowLock from ResponseDefinitions
 */
abstract class AOCSController extends OCSController {

	public function __construct(
		IRequest $request,
		protected LoggerInterface $logger,
		protected IL10N $n,
		protected string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * @param Exception|InternalError $e
	 * @return DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 */
	protected function handleError($e): DataResponse {
		$this->logger->error('An internal error or exception occurred: ' . $e->getMessage(), ['exception' => $e]);
		return new DataResponse(['message' => $this->n->t('An unexpected error occurred. More details can be found in the logs. Please reach out to your administration.')], Http::STATUS_INTERNAL_SERVER_ERROR);
	}

	/**
	 * @param PermissionError $e
	 * @return DataResponse<Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 */
	protected function handlePermissionError(PermissionError $e): DataResponse {
		$this->logger->warning('A permission error occurred: ' . $e->getMessage(), ['exception' => $e]);
		return new DataResponse(['message' => $this->n->t('A permission error occurred. More details can be found in the logs. Please reach out to your administration.')], Http::STATUS_FORBIDDEN);
	}

	/**
	 * @param NotFoundError $e
	 * @return DataResponse<Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 */
	protected function handleNotFoundError(NotFoundError $e): DataResponse {
		$this->logger->info('A not found error occurred: ' . $e->getMessage(), ['exception' => $e]);
		return new DataResponse(['message' => $this->n->t('A not found error occurred. More details can be found in the logs. Please reach out to your administration.')], Http::STATUS_NOT_FOUND);
	}

	/**
	 * @return DataResponse<Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	protected function handleConflictError(ConflictError $e): DataResponse {
		$this->logger->info('A conflict was encountered: ' . $e->getMessage(), ['exception' => $e]);
		return new DataResponse(['message' => $e->getMessage()], Http::STATUS_CONFLICT);
	}

	/**
	 * @return DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesRowLock}, array{}>
	 */
	protected function handleRowLockedError(RowLockedError $e): DataResponse {
		$this->logger->info('A locked row was encountered: ' . $e->getMessage(), ['exception' => $e]);
		return new DataResponse([
			'message' => $this->n->t('The row is locked by %s.', [$e->lock->getUserId()]),
			'lock' => $e->lock->jsonSerialize(),
		], Http::STATUS_LOCKED);
	}

	/**
	 * The answer to a caller without an account on a locked row: when the lock ends, not who holds it.
	 *
	 * @return DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesPublicRowLock}, array{}>
	 */
	protected function handlePublicRowLockedError(RowLockedError $e): DataResponse {
		$this->logger->info('A locked row was encountered: ' . $e->getMessage(), ['exception' => $e]);
		$lock = $e->lock->jsonSerialize();
		return new DataResponse([
			'message' => $this->n->t('The row is being edited by someone else. Try again later.'),
			'lock' => ['rowId' => $lock['rowId'], 'expiresAt' => $lock['expiresAt']],
		], Http::STATUS_LOCKED);
	}

	/**
	 * @param BadRequestError $e
	 * @return DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 */
	protected function handleBadRequestError(BadRequestError $e): DataResponse {
		$this->logger->warning('An bad request was encountered: ' . $e->getMessage(), ['exception' => $e]);
		return new DataResponse(['message' => $e->translatedMessage ?: $e->getMessage()], Http::STATUS_BAD_REQUEST);
	}

	/**
	 * @return DataResponse<Http::STATUS_BAD_REQUEST, TablesRowValidationError, array{}>
	 */
	protected function handleRowValidationError(RowValidationError $e): DataResponse {
		$this->logger->warning('An bad request was encountered: ' . $e->getMessage(), ['exception' => $e]);
		return new DataResponse(['message' => $e->translatedMessage ?: $e->getMessage(), 'errors' => $e->errors], Http::STATUS_BAD_REQUEST);
	}
}
