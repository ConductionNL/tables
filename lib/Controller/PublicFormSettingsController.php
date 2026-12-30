<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Service\PublicFormService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IAppConfig;
use OCP\IRequest;

/**
 * Turns forms for people without an account on or off. Only administrators may.
 */
class PublicFormSettingsController extends OCSController {
	public function __construct(
		IRequest $request,
		private readonly IAppConfig $appConfig,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * [api v2] Turn public forms on or off
	 *
	 * @param bool $enabled Whether a form page may be shared by link with people without an account
	 * @return DataResponse<Http::STATUS_OK, array{enabled: bool}, array{}>
	 *
	 * 200: Setting saved
	 */
	#[ApiRoute(verb: 'PUT', url: '/api/2/settings/public-forms')]
	public function update(bool $enabled): DataResponse {
		$this->appConfig->setValueBool(Application::APP_ID, PublicFormService::CONFIG_KEY, $enabled);
		return new DataResponse(['enabled' => $enabled]);
	}
}
