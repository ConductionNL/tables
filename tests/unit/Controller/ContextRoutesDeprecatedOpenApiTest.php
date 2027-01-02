<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The api/2/contexts routes are aliases of the api/2/applications routes; the OpenAPI document
 * marks each deprecated and names its twin.
 */
final class ContextRoutesDeprecatedOpenApiTest extends TestCase {
	public static function openApiFiles(): array {
		return [
			'openapi.json' => ['openapi.json'],
			'openapi-full.json' => ['openapi-full.json'],
		];
	}

	#[DataProvider('openApiFiles')]
	public function testEveryContextsOperationIsDeprecatedAndPointsAtItsApplicationsTwin(string $file): void {
		$spec = json_decode((string)file_get_contents(__DIR__ . '/../../../' . $file), true, 512, JSON_THROW_ON_ERROR);
		$count = 0;
		foreach ($spec['paths'] as $path => $operations) {
			if (!str_contains($path, '/api/2/contexts')) {
				continue;
			}
			$twinPath = str_replace('/api/2/contexts', '/api/2/applications', $path);
			foreach (['get', 'put', 'post', 'patch', 'delete'] as $method) {
				if (!isset($operations[$method])) {
					continue;
				}
				$count++;
				$twin = $spec['paths'][$twinPath][$method] ?? null;
				$this->assertNotNull($twin, $method . ' ' . $path . ' has no applications twin');
				$this->assertTrue($operations[$method]['deprecated'] ?? false, $method . ' ' . $path . ' is not deprecated');
				$this->assertArrayNotHasKey('deprecated', $twin, $method . ' ' . $twinPath . ' is deprecated');
				$this->assertStringContainsString($twinPath, $operations[$method]['description'] ?? '');
			}
		}
		$this->assertGreaterThan(0, $count);
	}
}
