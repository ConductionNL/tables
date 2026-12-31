<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ApplicationPreferencesController;
use OCA\Tables\Controller\ApplicationSettingsController;
use OCA\Tables\Controller\ContextPageController;
use OCA\Tables\Controller\FormPageShareController;
use OCA\Tables\Controller\MenuController;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use PHPUnit\Framework\TestCase;

/**
 * Every api/2/contexts route has an api/2/applications twin that reaches the same
 * controller method, so both forms answer the same and pass the same permission check.
 */
class ApplicationRouteAliasesTest extends TestCase {
	private const OLD = '/api/2/contexts';
	private const NEW = '/api/2/applications';

	public function testEveryContextRouteInRoutesPhpHasAnApplicationTwin(): void {
		$routes = (require __DIR__ . '/../../../appinfo/routes.php')['ocs'];
		$byKey = [];
		foreach ($routes as $route) {
			$byKey[$route['verb'] . ' ' . $route['url']] = $route['name'];
		}

		$checked = 0;
		foreach ($routes as $route) {
			if (!str_starts_with($route['url'], self::OLD)) {
				continue;
			}
			$twin = $route['verb'] . ' ' . self::NEW . substr($route['url'], strlen(self::OLD));
			$this->assertSame($route['name'], $byKey[$twin] ?? null, $twin . ' is missing or reaches another method');
			$checked++;
		}
		$this->assertGreaterThan(0, $checked);
	}

	public function testEveryContextRouteAttributeHasAnApplicationTwinOnTheSameMethod(): void {
		$checked = 0;
		foreach ([ContextPageController::class, ApplicationPreferencesController::class, ApplicationSettingsController::class, FormPageShareController::class, MenuController::class] as $controller) {
			foreach ((new \ReflectionClass($controller))->getMethods() as $method) {
				$routes = array_map(static fn (\ReflectionAttribute $attribute): array => $attribute->newInstance()->toArray(), $method->getAttributes(ApiRoute::class));
				$keys = array_map(static fn (array $route): string => $route['verb'] . ' ' . $route['url'], $routes);
				foreach ($routes as $route) {
					if (!str_starts_with($route['url'], self::OLD)) {
						continue;
					}
					$twin = $route['verb'] . ' ' . self::NEW . substr($route['url'], strlen(self::OLD));
					$this->assertContains($twin, $keys, $controller . '::' . $method->getName());
					$this->assertNotEmpty($method->getAttributes(RequirePermission::class), $controller . '::' . $method->getName() . ' has no permission attribute');
					$checked++;
				}
			}
		}
		$this->assertSame(30, $checked);
	}
}
