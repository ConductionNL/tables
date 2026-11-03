<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\TagService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\SystemTag\ISystemTag;
use Psr\Log\LoggerInterface;

/**
 * The Nextcloud system tags that tag columns can hold. These routes address no table or view;
 * core decides per tag who may see, assign and create it.
 *
 * @psalm-import-type TablesTag from ResponseDefinitions
 * @psalm-import-type TablesTagList from ResponseDefinitions
 */
class TagController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private readonly TagService $tagService,
		IL10N $n,
		string $userId,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] List the tags the user can assign to tag cells
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesTagList, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Tags returned
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/2/tags')]
	public function index(): DataResponse {
		try {
			return new DataResponse([
				'tags' => array_map(self::serialize(...), $this->tagService->findAssignable($this->userId)),
				'canCreate' => $this->tagService->canCreate($this->userId),
			]);
		} catch (\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Create a tag, or return the existing assignable tag of that name
	 *
	 * Whether users may create tags is the administrator's choice in the Nextcloud settings.
	 *
	 * @param string $name Name of the tag
	 * @return DataResponse<Http::STATUS_OK, TablesTag, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Tag created or found
	 * 400: The name is empty
	 * 403: The user may not create tags, or not assign the existing tag of that name
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/2/tags')]
	public function create(string $name): DataResponse {
		try {
			return new DataResponse(self::serialize($this->tagService->create($name, $this->userId)));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * @return TablesTag
	 */
	private static function serialize(ISystemTag $tag): array {
		return ['id' => (int)$tag->getId(), 'name' => $tag->getName()];
	}
}
