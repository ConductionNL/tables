<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\ApplicationArchiveService;
use OCA\Tables\Service\ApplicationTemplateService;
use OCA\Tables\Service\ManifestImportService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class ApplicationTemplateController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly ApplicationTemplateService $templateService,
		private readonly ManifestImportService $importService,
		private readonly ApplicationArchiveService $archiveService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] List the example applications that ship with Tables
	 *
	 * @return DataResponse<Http::STATUS_OK, list<array{slug: string, name: string, description: string, icon: string|null, tables: list<string>}>, array{}>
	 *
	 * 200: the templates, sorted by name
	 */
	#[NoAdminRequired]
	public function index(): DataResponse {
		return new DataResponse($this->templateService->list());
	}

	/**
	 * [api v2] Create a new application from an example application
	 *
	 * The new application, its tables, rows, pages and menu are owned by the
	 * requesting person, as for an imported application file.
	 *
	 * @param string $slug slug of the template
	 * @param string|null $name name of the new application; the template's name when empty
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: what the import did, with the new application's id
	 * 400: The template could not be imported
	 * 404: No template has this slug
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function create(string $slug, ?string $name = null): DataResponse {
		try {
			$manifest = ApplicationTemplateService::named($this->templateService->manifest($slug), $name);
			return new DataResponse($this->archiveService->importWithFiles(
				$manifest,
				$this->templateService->files($slug),
				$this->userId,
				fn (array $withFiles): array => $this->importService->importNew($withFiles, $this->userId),
			));
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}
}
