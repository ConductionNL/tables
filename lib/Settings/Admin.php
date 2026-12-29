<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Settings;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Service\ConfigService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Settings\ISettings;

/**
 * The Tables section of the administration settings: the row count above which
 * the table view reads one page at a time.
 */
class Admin implements ISettings {
	public function __construct(
		private ConfigService $configService,
		private IInitialState $initialState,
	) {
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState('rowsPagingThreshold', $this->configService->getRowsPagingThreshold());

		return new TemplateResponse(Application::APP_ID, 'admin');
	}

	#[\Override]
	public function getSection(): string {
		return 'additional';
	}

	#[\Override]
	public function getPriority(): int {
		return 50;
	}
}
