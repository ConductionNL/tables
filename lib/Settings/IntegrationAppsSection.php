<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Settings;

use OCP\App\IAppManager;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;

/**
 * Admin settings section that lists the apps applications built in Tables can use and that are not enabled.
 */
class IntegrationAppsSection implements ISettings {
	/**
	 * Apps whose data applications can show.
	 */
	public const INTEGRATION_APPS = ['calendar', 'contacts', 'deck', 'maps', 'spreed'];

	public function __construct(
		private IAppManager $appManager,
		private IURLGenerator $urlGenerator,
		private IL10N $l10n,
	) {
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		return new TemplateResponse('tables', 'settings-integration-apps', [
			'missingApps' => $this->missingApps(),
			'appsUrl' => $this->urlGenerator->linkToRoute('settings.AppSettings.viewApps'),
		], TemplateResponse::RENDER_AS_BLANK);
	}

	/**
	 * The integration apps that are not enabled on this instance, once each.
	 *
	 * @return list<array{id: string, name: string, installed: bool}>
	 */
	public function missingApps(): array {
		$missing = [];
		foreach (self::INTEGRATION_APPS as $appId) {
			if ($this->appManager->isEnabledForAnyone($appId)) {
				continue;
			}
			$missing[] = [
				'id' => $appId,
				'name' => $this->appName($appId),
				'installed' => $this->appManager->isInstalled($appId),
			];
		}
		return $missing;
	}

	#[\Override]
	public function getSection(): string {
		return 'additional';
	}

	#[\Override]
	public function getPriority(): int {
		return 60;
	}

	private function appName(string $appId): string {
		$names = [
			'calendar' => $this->l10n->t('Calendar'),
			'contacts' => $this->l10n->t('Contacts'),
			'deck' => $this->l10n->t('Deck'),
			'maps' => $this->l10n->t('Maps'),
			'spreed' => $this->l10n->t('Talk'),
		];
		return $names[$appId] ?? $appId;
	}
}
