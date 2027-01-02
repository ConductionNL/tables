<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\CalendarItemService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesCalendarItem from ResponseDefinitions
 */
class CalendarItemController extends AOCSController {
	public const MAX_LIMIT = 50;

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly CalendarItemService $calendarItemService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Search the user's calendars for events and tasks to put in a calendar item cell
	 *
	 * @param string $search Text to look for in the title
	 * @param int $limit The number of items to return, at least 1, at most 50, defaults to 20
	 * @param string $kinds The kinds of item to return, comma separated: event, task or both (the default)
	 * @return DataResponse<Http::STATUS_OK, list<TablesCalendarItem>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: Items returned
	 * 400: Invalid limit or kinds
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/2/calendar-items')]
	public function search(string $search = '', int $limit = 20, string $kinds = 'event,task'): DataResponse {
		if ($limit < 1) {
			return new DataResponse(['message' => $this->n->t('The limit must be at least 1.')], Http::STATUS_BAD_REQUEST);
		}
		$kindList = array_map('trim', explode(',', $kinds));
		if (!CalendarItemService::isValidKinds($kindList)) {
			return new DataResponse(['message' => $this->n->t('The kinds must be "event", "task" or both.')], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse($this->calendarItemService->search($this->userId, $search, min($limit, self::MAX_LIMIT), $kindList));
	}

	/**
	 * [api v2] Get a calendar item by its UID as the user sees it
	 *
	 * @param string $uid The iCalendar UID of the event or task
	 * @return DataResponse<Http::STATUS_OK, TablesCalendarItem, array{}>
	 *
	 * 200: Item returned, with available false when the user cannot see it or it no longer exists
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/2/calendar-items/item')]
	public function show(string $uid): DataResponse {
		return new DataResponse($this->calendarItemService->find($this->userId, $uid));
	}
}
