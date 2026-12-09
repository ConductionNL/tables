<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use Closure;
use InvalidArgumentException;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowDeleteRefusedError;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;

trait Errors {

	protected function handleError(Closure $callback): DataResponse {
		try {
			return new DataResponse($callback());
		} catch (BadRequestError $e) {
			$this->logger->warning('An bad request was encountered: ' . $e->getMessage(), ['exception' => $e]);
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		} catch (PermissionError $e) {
			$this->logger->warning('A permission error occurred: ' . $e->getMessage(), ['exception' => $e]);
			$message = ['message' => $e->getMessage()];
			return new DataResponse($message, Http::STATUS_FORBIDDEN);
		} catch (NotFoundError $e) {
			$this->logger->warning('A not found error occurred: ' . $e->getMessage(), ['exception' => $e]);
			$message = ['message' => $e->getMessage()];
			return new DataResponse($message, Http::STATUS_NOT_FOUND);
		} catch (RowDeleteRefusedError $e) {
			return $this->handleRowDeleteRefusedError($e);
		} catch (InvalidArgumentException $e) {
			$this->logger->warning('An invalid request occurred: ' . $e->getMessage(), ['exception' => $e]);
			$message = ['message' => $e->getMessage()];
			return new DataResponse($message, Http::STATUS_BAD_REQUEST);
		} catch (InternalError|\Exception $e) {
			$this->logger->error('An internal error or exception occurred: ' . $e->getMessage(), ['exception' => $e]);
			$message = ['message' => $e->getMessage()];
			return new DataResponse($message, Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * A delete refused because of the delete behaviour of a relation: 403 when a cascade
	 * reaches rows the user may not delete, 409 otherwise.
	 *
	 * @return DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_CONFLICT, array{message: string}, array{}>
	 */
	protected function handleRowDeleteRefusedError(RowDeleteRefusedError $e): DataResponse {
		$this->logger->info('A row delete was refused: ' . $e->getMessage(), ['exception' => $e]);
		return new DataResponse(['message' => $e->getMessage()], $e->isPermissionRefusal() ? Http::STATUS_FORBIDDEN : Http::STATUS_CONFLICT);
	}
}
