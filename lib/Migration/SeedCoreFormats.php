<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\Db\Format;
use OCA\Tables\Db\FormatMapper;
use OCA\Tables\Service\FailingValuesCounter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Override;

/**
 * Installs the formats shipped with the app, and refreshes them when the app ships a new version.
 * Administrators can only enable or disable these formats, so a refresh keeps that choice. When a
 * format is installed or a refresh changes its rule, the failing values of the columns using the
 * format are counted again.
 *
 * A shipped format can be a synonym of another one: it names that format in aliasOf instead of
 * having a type, version and rule of its own, and is installed with the other format's. url is
 * such a synonym of uri, because some OpenAPI documents write url where they mean uri.
 *
 * @psalm-type CoreFormatDefinition = array{
 *     technicalName: string,
 *     label: string,
 *     example: ?string,
 *     type: string,
 *     version: string,
 *     rule: array<string, mixed>,
 * }
 * @psalm-type CoreFormatEntry = array{
 *     technicalName: string,
 *     label: string,
 *     example: ?string,
 *     aliasOf?: string,
 *     type?: string,
 *     version?: string,
 *     rule?: array<string, mixed>,
 * }
 */
class SeedCoreFormats implements IRepairStep {
	private const DEFINITIONS_FILE = __DIR__ . '/../Formats/core-formats.json';

	public function __construct(
		private readonly FormatMapper $formatMapper,
		private readonly ITimeFactory $timeFactory,
		private readonly FailingValuesCounter $failingValuesCounter,
	) {
	}

	#[Override]
	public function getName(): string {
		return 'Installing the core column formats';
	}

	#[Override]
	public function run(IOutput $output): void {
		$installedFormats = [];
		foreach ($this->formatMapper->findAll() as $format) {
			$installedFormats[$format->getTechnicalName()] = $format;
		}

		$now = $this->timeFactory->getDateTime()->format('Y-m-d H:i:s');
		foreach (self::loadDefinitions() as $definition) {
			$installedFormat = $installedFormats[$definition['technicalName']] ?? null;
			if ($installedFormat === null) {
				$this->formatMapper->insert($this->createFormat($definition, $now));
				// columns imported with this format before it was shipped are checked from now on
				$this->failingValuesCounter->recountColumnsUsingFormat($definition['type'], $definition['technicalName']);
				continue;
			}
			if ($this->isCoreFormatWithoutSource($installedFormat)) {
				$installedFormat->setSource(Format::SOURCE_CORE);
			}
			$previousRule = $installedFormat->getRuleAsArray();
			if ($installedFormat->isShippedWithTables() && $installedFormat->getVersion() !== $definition['version']) {
				$this->applyDefinition($installedFormat, $definition);
			}
			if ($installedFormat->getUpdatedFields() !== []) {
				$installedFormat->setUpdatedAt($now);
				$this->formatMapper->update($installedFormat);
			}
			if ($installedFormat->getRuleAsArray() !== $previousRule) {
				$this->failingValuesCounter->recountColumnsUsingFormat($installedFormat->getType(), $installedFormat->getTechnicalName());
			}
		}
	}

	/**
	 * Formats seeded before the source column existed have its default, custom, and no creator.
	 */
	private function isCoreFormatWithoutSource(Format $format): bool {
		return $format->getSource() === Format::SOURCE_CUSTOM && $format->getCreatedBy() === null;
	}

	/**
	 * @param CoreFormatDefinition $definition
	 */
	private function createFormat(array $definition, string $now): Format {
		$format = new Format();
		$format->setTechnicalName($definition['technicalName']);
		$this->applyDefinition($format, $definition);
		$format->setEnabled(true);
		$format->setSource(Format::SOURCE_CORE);
		$format->setCreatedAt($now);
		$format->setUpdatedAt($now);
		return $format;
	}

	/**
	 * @param CoreFormatDefinition $definition
	 */
	private function applyDefinition(Format $format, array $definition): void {
		$format->setLabel($definition['label']);
		$format->setExample($definition['example']);
		$format->setType($definition['type']);
		$format->setRule(json_encode($definition['rule'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		$format->setVersion($definition['version']);
	}

	/**
	 * The shipped formats, each synonym with the type, version and rule of the format it names.
	 *
	 * @return list<CoreFormatDefinition>
	 */
	public static function loadDefinitions(): array {
		/** @var list<CoreFormatEntry> $entries */
		$entries = json_decode((string)file_get_contents(self::DEFINITIONS_FILE), true, flags: JSON_THROW_ON_ERROR);
		$entriesByName = array_column($entries, null, 'technicalName');

		$definitions = [];
		foreach ($entries as $entry) {
			$source = isset($entry['aliasOf']) ? $entriesByName[$entry['aliasOf']] ?? null : $entry;
			if ($source === null || isset($source['aliasOf']) || !isset($source['type'], $source['version'], $source['rule'])) {
				throw new \UnexpectedValueException('The core format ' . $entry['technicalName'] . ' names no format with a rule');
			}
			$definitions[] = [
				'technicalName' => $entry['technicalName'],
				'label' => $entry['label'],
				'example' => $entry['example'],
				'type' => $source['type'],
				'version' => $source['version'],
				'rule' => $source['rule'],
			];
		}
		return $definitions;
	}
}
