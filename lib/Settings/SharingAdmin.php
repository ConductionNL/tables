<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Settings;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Service\PublicFormService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\Settings\ISettings;
use OCP\Util;

/**
 * The Tables section of the sharing settings: whether form pages may be shared with
 * people without an account.
 */
class SharingAdmin implements ISettings {
	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly IInitialState $initialState,
	) {
	}

	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState('publicForms', $this->appConfig->getValueBool(Application::APP_ID, PublicFormService::CONFIG_KEY, false));
		Util::addScript(Application::APP_ID, 'tables-settings-admin');
		return new TemplateResponse(Application::APP_ID, 'settings-admin');
	}

	public function getSection(): string {
		return 'sharing';
	}

	public function getPriority(): int {
		return 90;
	}
}
