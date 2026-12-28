<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\TooManyRequestsError;
use OCA\Tables\Service\AddressSearchService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class AddressSearchController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private readonly AddressSearchService $service,
		IL10N $n,
		string $userId,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Look up the points of an address, when an admin turned the address search on
	 *
	 * @param string $address The address to look up
	 * @return DataResponse<Http::STATUS_OK, list<array{label: string, latitude: float, longitude: float}>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: The matching places, best match first
	 * 400: The address is empty or too long
	 * 404: The address search is turned off
	 * 429: Another address search ran in this second
	 * 500: The search service is not available
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function search(string $address): DataResponse {
		try {
			return new DataResponse($this->service->search($address));
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (TooManyRequestsError $e) {
			return new DataResponse(['message' => $this->n->t('One address search per second, try again')], Http::STATUS_TOO_MANY_REQUESTS);
		} catch (InternalError $e) {
			return new DataResponse(['message' => $this->n->t('The address search is not available')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
