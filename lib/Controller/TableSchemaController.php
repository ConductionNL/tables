<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Service\TableSchemaService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\DB\Exception;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Tables as JSON Schema 2020-12, for clients and tools that describe objects that way.
 */
class TableSchemaController extends AOCSController {
	public const SCHEMA_CONTENT_TYPE = 'application/schema+json; charset=utf-8';

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly TableSchemaService $schemaService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Export a table as JSON Schema
	 *
	 * The schema describes a row in the object shape: one property per column, under the name the
	 * object shape gives the column, with the values the column holds as the object shape reads and
	 * writes them (a relation holds the row id of its target), and the row's metadata in @self,
	 * which is read-only and not required. A column that is not mandatory may hold null. Standard
	 * keywords carry what JSON Schema can express; the rest travels in x-tables-* keywords, so the
	 * export imports back without loss; @self becomes no column. The schema is the response itself, as
	 * application/schema+json without the OCS envelope and whatever the requested format, so its
	 * $id resolves to it.
	 *
	 * @param int $id Table ID
	 * @return JSONResponse<Http::STATUS_OK, array<string, mixed>, array{'Content-Type': string}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: JSON Schema of the table
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, type: Application::NODE_TYPE_TABLE, idParam: 'id')]
	public function export(int $id): JSONResponse|DataResponse {
		try {
			$response = new JSONResponse($this->schemaService->export($id, $this->userId), Http::STATUS_OK, ['Content-Type' => self::SCHEMA_CONTENT_TYPE]);
			// JSONResponse sets application/json after the headers it is given
			$response->addHeader('Content-Type', self::SCHEMA_CONTENT_TYPE);
			return $response;
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception|InternalError $e) {
			return $this->handleError($e);
		}
	}

}
