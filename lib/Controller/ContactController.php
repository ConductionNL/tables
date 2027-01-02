<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\ContactService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesContact from ResponseDefinitions
 */
class ContactController extends AOCSController {
	public const MAX_LIMIT = 50;

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly ContactService $contactService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Search the user's address books for contacts to put in a contact cell
	 *
	 * @param string $search Text to look for in the name, organisation, nickname or email address
	 * @param int $limit The number of contacts to return, at least 1, at most 50, defaults to 20
	 * @return DataResponse<Http::STATUS_OK, list<TablesContact>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: Contacts returned
	 * 400: Invalid limit
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/2/contacts')]
	public function search(string $search = '', int $limit = 20): DataResponse {
		if ($limit < 1) {
			return new DataResponse(['message' => $this->n->t('The limit must be at least 1.')], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse($this->contactService->search($this->userId, $search, min($limit, self::MAX_LIMIT)));
	}

	/**
	 * [api v2] Get a contact by its UID as the user sees it
	 *
	 * @param string $uid The vCard UID of the contact
	 * @return DataResponse<Http::STATUS_OK, TablesContact, array{}>
	 *
	 * 200: Contact returned, with available false when the user cannot see it or it no longer exists
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/2/contacts/contact')]
	public function show(string $uid): DataResponse {
		return new DataResponse($this->contactService->find($this->userId, $uid));
	}
}
