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
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\AppTemplateService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesAppTemplate from ResponseDefinitions
 */
class AppTemplateController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly AppTemplateService $templateService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Save an application as a template
	 *
	 * The template is the manifest of the application as it is now, owned by the user
	 * who saves it. Rows are left out unless their tables are named.
	 *
	 * @param int $contextId ID of the application
	 * @param string $name Name of the template
	 * @param list<string> $rows Slugs of the tables whose rows the template carries
	 * @return DataResponse<Http::STATUS_OK, TablesAppTemplate, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: Template saved
	 * 400: No or too long a name, or a table slug the application does not have
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	public function save(int $contextId, string $name, array $rows = []): DataResponse {
		try {
			return new DataResponse($this->templateService->save($contextId, $this->userId, $name, array_values(array_map('strval', $rows))));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (DoesNotExistException $e) {
			return $this->handleNotFoundError(new NotFoundError($e->getMessage()));
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] List the application templates the user may use
	 *
	 * @return DataResponse<Http::STATUS_OK, list<TablesAppTemplate>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Templates returned, newest first
	 */
	#[NoAdminRequired]
	public function index(): DataResponse {
		try {
			return new DataResponse($this->templateService->findForUser($this->userId));
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] List every application template of the instance
	 *
	 * Lets an admin see the templates of all users, to curate which are instance-wide.
	 * Admins only.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<TablesAppTemplate>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Templates returned, newest first
	 * 403: The user is not an admin
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	public function indexAll(): DataResponse {
		try {
			return new DataResponse($this->templateService->findAllForAdmin($this->userId));
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Create an application from a template
	 *
	 * Creates a new application owned by the user with the tables, pages, widgets and
	 * menu of the template, and rows only when the template has them.
	 *
	 * @param int $templateId ID of the template
	 * @param string|null $name Name of the new application; without it the name the template was saved with
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: Application created; `context` is its ID
	 * 400: Too long a name, or the template no longer imports
	 * 404: The user may not use a template with this ID
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	public function createApplication(int $templateId, ?string $name = null): DataResponse {
		try {
			return new DataResponse($this->templateService->createApplication($templateId, $this->userId, $name));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Make an application template instance-wide, or take that back
	 *
	 * An instance-wide template is offered to every user when they create an
	 * application. Admins only.
	 *
	 * @param int $templateId ID of the template
	 * @param bool $instanceWide Whether every user may use the template
	 * @return DataResponse<Http::STATUS_OK, TablesAppTemplate, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Template updated
	 * 403: The user is not an admin
	 * 404: There is no template with this ID
	 */
	#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
	#[UserRateLimit(limit: 20, period: 60)]
	public function setInstanceWide(int $templateId, bool $instanceWide): DataResponse {
		try {
			return new DataResponse($this->templateService->setInstanceWide($templateId, $this->userId, $instanceWide));
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Delete an application template
	 *
	 * Only the template is removed; applications made from it stay.
	 *
	 * @param int $templateId ID of the template
	 * @return DataResponse<Http::STATUS_OK, TablesAppTemplate, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Template deleted
	 * 404: The user has no template with this ID
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function destroy(int $templateId): DataResponse {
		try {
			return new DataResponse($this->templateService->delete($templateId, $this->userId));
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}
}
