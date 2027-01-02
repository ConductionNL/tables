<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables;

use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Service\PublicFormService;
use OCP\App\IAppManager;
use OCP\Capabilities\ICapability;
use OCP\IAppConfig;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Class Capabilities
 *
 * @package OCA\Tables
 */
class Capabilities implements ICapability {
	public function __construct(
		private readonly IAppManager $appManager,
		private readonly LoggerInterface $logger,
		private readonly IConfig $config,
		private readonly CircleHelper $circleHelper,
		private readonly IAppConfig $appConfig,
	) {
	}

	/**
	 *
	 * @return array{tables: array{enabled: bool, version: string, apiVersions: list<string>, features: list<string>, isCirclesEnabled: bool, publicForms: bool, column_types: list<string>}}
	 *
	 * @inheritDoc
	 */
	public function getCapabilities(): array {
		$textColumnVariant = 'text-rich';
		if (version_compare($this->config->getSystemValueString('version', '0.0.0'), '26.0.0', '<')) {
			$textColumnVariant = 'text-long';
		}

		return [
			'tables' => [
				'enabled' => $this->appManager->isEnabledForUser('tables'),
				'version' => $this->appManager->getAppVersion('tables'),
				'apiVersions' => [
					'1.0',
					'2.0',
					'2.1',
				],
				'features' => [
					'favorite',
					'archive',
					'applications',
					'formats',
				],
				'isCirclesEnabled' => $this->circleHelper->isCirclesEnabled(),
				'publicForms' => $this->appConfig->getValueBool('tables', PublicFormService::CONFIG_KEY, false),
				'column_types' => [
					'text-line',
					$textColumnVariant,
					'text-link',
					'number',
					'number-stars',
					'number-progress',
					'selection',
					'selection-multi',
					'selection-check',
					'datetime',
					'datetime-date',
					'datetime-time',
					'usergroup',
					'tag',
					'json',
					'file',
					'array-text-line',
					'array-number',
					'array-datetime',
					'array-datetime-date',
					'array-datetime-time',
				]
			],
		];
	}
}
