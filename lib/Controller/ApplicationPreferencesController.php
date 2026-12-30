<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\ApplicationPreferencesService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesContextPreferences from ResponseDefinitions
 */
class ApplicationPreferencesController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly ApplicationPreferencesService $preferencesService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Get the own preferences in an application
	 *
	 * @param int $contextId ID of the application
	 * @return DataResponse<Http::STATUS_OK, TablesContextPreferences, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Preferences returned, empty when the user has none
	 * 403: No permissions
	 * 404: Not found, also when the user cannot open the application
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'GET', url: '/api/2/contexts/{contextId}/preferences', requirements: ['contextId' => '\d+'])]
	#[ApiRoute(verb: 'GET', url: '/api/2/applications/{contextId}/preferences', requirements: ['contextId' => '\d+'], postfix: 'application')]
	public function show(int $contextId): DataResponse {
		try {
			return new DataResponse($this->preferencesService->get($contextId, $this->userId));
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		}
	}

	/**
	 * [api v2] Replace the own preferences in an application
	 *
	 * An empty object removes them. Other users never see them and export leaves them out.
	 *
	 * @param int $contextId ID of the application
	 * @param array<string, mixed> $preferences All own preferences, by name
	 * @return DataResponse<Http::STATUS_OK, TablesContextPreferences, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Preferences stored
	 * 400: Not an object, or too large
	 * 403: No permissions
	 * 404: Not found, also when the user cannot open the application
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_READ, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/contexts/{contextId}/preferences', requirements: ['contextId' => '\d+'])]
	#[ApiRoute(verb: 'PUT', url: '/api/2/applications/{contextId}/preferences', requirements: ['contextId' => '\d+'], postfix: 'application')]
	public function update(int $contextId, array $preferences = []): DataResponse {
		try {
			return new DataResponse($this->preferencesService->set($contextId, $preferences, $this->userId));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		}
	}
}
