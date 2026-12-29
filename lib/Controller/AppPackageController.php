<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use InvalidArgumentException;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Service\AppPackageService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class AppPackageController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly AppPackageService $appPackageService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Generate an installable Nextcloud app from an application
	 *
	 * The ZIP holds one app directory with its own id, name and version and the
	 * application's manifest, and supports the same Nextcloud versions as Tables.
	 *
	 * @param int $contextId ID of the application
	 * @param string $version version of the generated app, as major.minor.patch
	 *
	 * @return DataDownloadResponse<Http::STATUS_OK, 'application/zip', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: the app as a ZIP
	 * 400: The version is not major.minor.patch
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[UserRateLimit(limit: 20, period: 60)]
	public function generate(int $contextId, string $version): DataDownloadResponse|DataResponse {
		try {
			$package = $this->appPackageService->generate($contextId, $this->userId, $version);
			return new DataDownloadResponse($package['content'], $package['fileName'], 'application/zip');
		} catch (InvalidArgumentException $e) {
			return $this->handleBadRequestError(new BadRequestError($e->getMessage()));
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (DoesNotExistException $e) {
			return $this->handleNotFoundError(new NotFoundError($e->getMessage()));
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}
}
