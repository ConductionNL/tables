<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\ApplicationSettingsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesContextSettings from ResponseDefinitions
 */
class ApplicationSettingsController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly ApplicationSettingsService $settingsService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Get the settings of an application with their schema
	 *
	 * @param int $contextId ID of the application
	 * @return DataResponse<Http::STATUS_OK, TablesContextSettings, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Settings returned, empty when the application declares none
	 * 403: No permissions
	 * 404: Not found, also when the user has no access to the application
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'GET', url: '/api/2/contexts/{contextId}/settings', requirements: ['contextId' => '\d+'])]
	#[ApiRoute(verb: 'GET', url: '/api/2/applications/{contextId}/settings', requirements: ['contextId' => '\d+'], postfix: 'application')]
	public function show(int $contextId): DataResponse {
		try {
			return new DataResponse($this->settingsService->get($contextId, $this->userId));
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (InternalError $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Declare the settings schema of an application
	 *
	 * The schema is an object schema: `{type: "object", properties: {<name>: {type, enum?}}, required?}`,
	 * with types string, integer, number, boolean, array and object.
	 *
	 * @param int $contextId ID of the application
	 * @param array<string, mixed> $schema The schema of the settings
	 * @return DataResponse<Http::STATUS_OK, TablesContextSettings, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Schema stored
	 * 400: Invalid schema
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/contexts/{contextId}/settings/schema', requirements: ['contextId' => '\d+'])]
	#[ApiRoute(verb: 'PUT', url: '/api/2/applications/{contextId}/settings/schema', requirements: ['contextId' => '\d+'], postfix: 'application')]
	public function updateSchema(int $contextId, array $schema): DataResponse {
		try {
			return new DataResponse($this->settingsService->setSchema($contextId, $schema, $this->userId));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (InternalError $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Change the settings of an application
	 *
	 * The values replace the stored ones and must match the declared schema.
	 *
	 * @param int $contextId ID of the application
	 * @param array<string, mixed> $values All settings, by name
	 * @return DataResponse<Http::STATUS_OK, TablesContextSettings, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Settings stored
	 * 400: A value that the schema does not declare or allow, or a missing required setting
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/contexts/{contextId}/settings/values', requirements: ['contextId' => '\d+'])]
	#[ApiRoute(verb: 'PUT', url: '/api/2/applications/{contextId}/settings/values', requirements: ['contextId' => '\d+'], postfix: 'application')]
	public function updateValues(int $contextId, array $values): DataResponse {
		try {
			return new DataResponse($this->settingsService->setValues($contextId, $values, $this->userId));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (InternalError $e) {
			return $this->handleError($e);
		}
	}
}
