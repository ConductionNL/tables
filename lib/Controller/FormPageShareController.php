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
use OCA\Tables\Service\PublicFormService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Security\Events\ValidatePasswordPolicyEvent;
use OCP\Security\PasswordContext;
use Psr\Log\LoggerInterface;

class FormPageShareController extends AOCSController {

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly PublicFormService $publicFormService,
		private readonly IEventDispatcher $eventDispatcher,
		private readonly IURLGenerator $urlGenerator,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Share a form page by link, for submitting only
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the form page
	 * @param ?string $password (Optional) A password to protect the link with
	 * @return DataResponse<Http::STATUS_OK, array{shareToken: string, url: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Link created
	 * 400: The password does not meet the password policy, or the form lists a column a visitor may not fill
	 * 403: No permissions
	 * 404: Not found, the page is no form page, or public forms are turned off
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 600)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'POST', url: '/api/2/contexts/{contextId}/pages/{pageId}/share', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	public function create(int $contextId, int $pageId, ?string $password = null): DataResponse {
		if ($password !== null) {
			try {
				$this->eventDispatcher->dispatchTyped(new ValidatePasswordPolicyEvent($password, PasswordContext::SHARING));
			} catch (\Exception $e) {
				return $this->handleBadRequestError(new BadRequestError($e->getMessage(), $e->getCode(), $e));
			}
		}

		try {
			$share = $this->publicFormService->share($contextId, $pageId, $password);
			$token = (string)$share->getToken();
			return new DataResponse([
				'shareToken' => $token,
				'url' => $this->urlGenerator->linkToRouteAbsolute('tables.publicSharePage.showShare', ['token' => $token]),
			]);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}
}
