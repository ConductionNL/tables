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
use OCA\Tables\Service\ApplicationArchiveLayout;
use OCA\Tables\Service\ApplicationArchiveService;
use OCA\Tables\Service\ApplicationTemplateService;
use OCA\Tables\Service\BuildiqManifestConverter;
use OCA\Tables\Service\ManifestImportService;
use OCA\Tables\Service\ManifestService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class ManifestController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly ManifestService $manifestService,
		private readonly ManifestImportService $importService,
		private readonly BuildiqManifestConverter $buildiqConverter,
		private readonly ApplicationArchiveService $archiveService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Export an application as a manifest
	 *
	 * The manifest names tables and pages by slug and columns and views by technical
	 * name, carries its format version and validates against the manifest JSON Schema.
	 * It holds only the tables and views the requesting person may read. The rows of the
	 * tables named in `rows` go along under `rows`, keyed by row uuid, with relation cells
	 * naming their target row by uuid; only rows the requesting person may read.
	 *
	 * @param int $contextId ID of the application
	 * @param list<string> $rows slugs of the application's tables whose rows go along
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: the manifest of the application
	 * 400: Rows were asked for a table the manifest does not carry
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	public function export(int $contextId, array $rows = []): DataResponse {
		try {
			return new DataResponse($this->manifestService->export($contextId, $this->userId, array_values(array_map('strval', $rows))));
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
	 * [api v2] Export an application as a ZIP file with its rows
	 *
	 * The ZIP holds `manifest.json`, the manifest without rows, and one
	 * `rows/<table slug>.json` per exported table with the rows the requesting person
	 * may read, each with its uuid and its cells; relation cells name their target row
	 * by uuid.
	 *
	 * @param int $contextId ID of the application
	 *
	 * @return StreamResponse<Http::STATUS_OK, array{Content-Type: 'application/vnd.nextcloud.tables.app+zip'}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: the application as an application file (a ZIP)
	 * 400: The application could not be exported, for example because its ZIP would exceed a size limit of the import
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	public function exportArchive(int $contextId): StreamResponse|DataResponse {
		try {
			['name' => $name, 'stream' => $stream, 'size' => $size] = $this->archiveService->exportFile($contextId, $this->userId);
			$response = new StreamResponse($stream, Http::STATUS_OK, ['Content-Type' => ApplicationArchiveLayout::MIME_TYPE]);
			$response->addHeader('Content-Disposition', ApplicationArchiveLayout::contentDisposition($name));
			$response->addHeader('Content-Length', (string)$size);
			return $response;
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
	 * [api v2] Preview importing a manifest into an application
	 *
	 * A dry run: nothing is written. Lists per table, column, view, page and menu item
	 * whether an import would `create`, `change` or `keep` it, matched by slug (columns
	 * and views by technical name). An item on the instance but not in the manifest is
	 * `absent`; an item that cannot be applied, such as a column whose type differs, is
	 * `refuse` with a reason. `relations` lists relation columns whose target table is
	 * neither in the manifest nor in the application. With `delete`, `absent` items would be
	 * deleted and `breaks` lists the relation columns that would lose their target and the links
	 * that would. A table something outside the application uses is kept and listed under
	 * `kept` with the reason: another application holds it, it is shared on its own, or a
	 * relation column of another table points at it. The start page is never deleted. With `source=buildiq` the manifest is a buildiq application package, mapped first;
	 * `dropped` then lists what Tables leaves out.
	 *
	 * @param int $contextId ID of the application
	 * @param array<string, mixed>|null $manifest the manifest to import; without it the answer is 400
	 * @param bool $delete whether the import would delete what the manifest lacks
	 * @param string $source `buildiq` for a buildiq application package, empty for a Tables manifest
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: what an import would do
	 * 400: The manifest does not match the manifest schema
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	public function preview(int $contextId, ?array $manifest = null, bool $delete = false, string $source = ''): DataResponse {
		try {
			['manifest' => $manifest, 'dropped' => $dropped] = $this->fromSource($manifest, $source);
			return new DataResponse($this->importService->preview($contextId, $manifest, $this->userId, $delete) + $dropped);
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
	 * [api v2] Import a manifest into an application
	 *
	 * Creates the tables, columns, views and pages that are missing and updates the ones that
	 * changed, matched by slug and technical name, in one transaction. The menu takes the
	 * manifest's items in its order, followed by the items the manifest does not have.
	 * Existing ids are kept. Nothing is deleted unless `delete` is given: then the tables,
	 * columns, views, pages and menu items the manifest lacks are deleted in the same
	 * transaction, with what depends on them, except a table something outside the
	 * application uses: it is kept and listed under `kept` with the reason, and the import
	 * goes on with the rest. A manifest the preview refuses an item of is not applied.
	 *
	 * @param int $contextId ID of the application
	 * @param array<string, mixed>|null $manifest the manifest to import; without it the answer is 400
	 * @param bool $delete whether to delete what the manifest lacks
	 * @param string $source `buildiq` for a buildiq application package, mapped first, empty for a Tables manifest
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: the applied plan and the id of every table of the manifest by slug
	 * 400: The manifest is invalid or the import refuses an item
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	public function import(int $contextId, ?array $manifest = null, bool $delete = false, string $source = ''): DataResponse {
		try {
			['manifest' => $manifest, 'dropped' => $dropped] = $this->fromSource($manifest, $source);
			return new DataResponse($this->importService->import($contextId, $manifest, $this->userId, $delete) + $dropped);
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
	 * [api v2] Preview importing a manifest as a new application
	 *
	 * A dry run: nothing is written. Every table, column, view, page and menu item is
	 * `create`; the start page is `change`, since a new application already has one, or
	 * `refuse` when the manifest gives it another slug. `relations` lists relation columns
	 * whose target is not in the manifest. With `source=buildiq` the manifest is a buildiq
	 * application package, mapped first; `dropped` then lists what Tables leaves out. When
	 * an earlier import of the package made an application the person owns, the preview is
	 * of an import into that application, named under `context`.
	 *
	 * @param array<string, mixed>|null $manifest the manifest to import; without it the answer is 400
	 * @param string $source `buildiq` for a buildiq application package, empty for a Tables manifest
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: what an import would do
	 * 400: The manifest does not match the manifest schema
	 * 403: The application an earlier import made may no longer be managed by the person
	 */
	#[NoAdminRequired]
	public function previewNew(?array $manifest = null, string $source = ''): DataResponse {
		try {
			['manifest' => $manifest, 'dropped' => $dropped] = $this->fromSource($manifest, $source);
			$plan = $source === BuildiqManifestConverter::SOURCE ? $this->importService->previewNewOrUpdate($manifest, $this->userId) : $this->importService->previewNew($manifest);
			return new DataResponse($plan + $dropped);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Import a manifest as a new application
	 *
	 * Creates an application owned by the requesting person, named after the manifest's
	 * application, and imports the manifest into it in one go. A manifest the preview
	 * refuses an item of creates nothing. With `source=buildiq` the manifest is a buildiq
	 * application package, mapped first; `dropped` then lists what Tables left out. When an
	 * earlier import of the package made an application the person owns, that application
	 * is updated instead, behind the same permission check as an import into it, and
	 * `updated` is true.
	 *
	 * @param array<string, mixed>|null $manifest the manifest to import; without it the answer is 400
	 * @param string $source `buildiq` for a buildiq application package, empty for a Tables manifest
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: the id of the new application, the applied plan and the id of every table by slug
	 * 400: The manifest is invalid or the import refuses an item
	 * 403: The application an earlier import made may no longer be managed by the person
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function importNew(?array $manifest = null, string $source = ''): DataResponse {
		try {
			['manifest' => $manifest, 'dropped' => $dropped] = $this->fromSource($manifest, $source);
			$result = $source === BuildiqManifestConverter::SOURCE ? $this->importService->importNewOrUpdate($manifest, $this->userId) : $this->importService->importNew($manifest, $this->userId);
			return new DataResponse($result + $dropped);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * @param array<string, mixed>|null $manifest
	 * @return array{manifest: array<string, mixed>, dropped: array{dropped?: list<array{path: string, reason: string}>}}
	 * @throws BadRequestError for an unknown source
	 */
	private function fromSource(?array $manifest, string $source): array {
		$manifest = self::required($manifest);
		if ($source === '') {
			return ['manifest' => $manifest, 'dropped' => []];
		}
		if ($source !== BuildiqManifestConverter::SOURCE) {
			throw new BadRequestError('Unknown manifest source ' . $source);
		}
		$converted = $this->buildiqConverter->convert($manifest);
		return ['manifest' => $converted['manifest'], 'dropped' => ['dropped' => $converted['dropped']]];
	}

	/**
	 * @param array<string, mixed>|null $manifest
	 * @return array<string, mixed>
	 * @throws BadRequestError when the request carries no manifest
	 */
	private static function required(?array $manifest): array {
		if ($manifest === null) {
			throw new BadRequestError('The request has no manifest: send the manifest as the field manifest.');
		}
		return $manifest;
	}

	/**
	 * [api v2] Import an application ZIP into an application
	 *
	 * Reads the uploaded ZIP (form field `archive`) as written by the ZIP export, within
	 * the size limits the admin configured, and imports it like a manifest with rows. Its
	 * files go into a new folder named after the application in the requesting person's
	 * home, and file cells point at them; a failed import removes that folder.
	 *
	 * @param int $contextId ID of the application
	 * @param bool $delete whether the import deletes what the manifest lacks, keeping a table something outside the application uses, as the manifest import does
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: what the import did
	 * 400: The upload is missing, too large, not an application ZIP or refused by the import
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	public function importArchive(int $contextId, bool $delete = false): DataResponse {
		try {
			return new DataResponse($this->archiveService->import(
				$this->uploadedArchivePath(),
				$this->userId,
				fn (array $manifest): array => $this->importService->import($contextId, $manifest, $this->userId, $delete),
				fn (array $manifest): array => $this->importService->keptRows($contextId, $manifest, $this->userId),
			));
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
	 * [api v2] Import an application ZIP as a new application
	 *
	 * Creates an application owned by the requesting person from the uploaded ZIP (form
	 * field `archive`), within the size limits the admin configured. Its files go into a
	 * new folder named after the application in that person's home. A refused or failing
	 * import leaves nothing behind.
	 *
	 * @param string $name the name of the new application; empty keeps the name in the file
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: what the import did, with the new application's id
	 * 400: The upload is missing, too large, not an application ZIP or refused by the import
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function importArchiveNew(string $name = ''): DataResponse {
		try {
			return new DataResponse($this->archiveService->import(
				$this->uploadedArchivePath(),
				$this->userId,
				fn (array $manifest): array => $this->importService->importNew(ApplicationTemplateService::named($manifest, $name), $this->userId),
			));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Preview importing an application file as a new application
	 *
	 * Reads the uploaded application file (form field `archive`) within the admin's size
	 * limits and answers what importing it as a new application would create, plus the
	 * number of rows each table brings and the name of the application in the file.
	 * Nothing is written.
	 *
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_BAD_REQUEST, array{message: string}, array{}>
	 *
	 * 200: what an import would create
	 * 400: The upload is missing, too large, not an application file or does not match the manifest schema
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function previewArchiveNew(): DataResponse {
		try {
			$manifest = $this->archiveService->read($this->uploadedArchivePath());
			$rows = array_map(static fn (mixed $tableRows): int => is_array($tableRows) ? count($tableRows) : 0, (array)($manifest['rows'] ?? []));
			return new DataResponse($this->importService->previewNew($manifest) + ['rowCounts' => $rows, 'application' => ['name' => (string)($manifest['application']['name'] ?? '')]]);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * @throws BadRequestError when no archive was uploaded
	 */
	private function uploadedArchivePath(): string {
		$file = $this->request->getUploadedFile('archive');
		if (!is_array($file) || !isset($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
			throw new BadRequestError('No application archive was uploaded');
		}
		return (string)$file['tmp_name'];
	}
}
