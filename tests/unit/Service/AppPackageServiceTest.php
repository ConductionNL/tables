<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\AppPackageService;
use OCA\Tables\Service\ManifestService;
use OCP\App\IAppManager;
use OCP\ITempManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class AppPackageServiceTest extends TestCase {
	private ManifestService&MockObject $manifestService;
	private ITempManager&MockObject $tempManager;
	private AppPackageService $service;
	/** @var list<string> */
	private array $tempFiles = [];

	protected function setUp(): void {
		$this->manifestService = $this->createMock(ManifestService::class);
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppInfo')->with('tables')->willReturn([
			'dependencies' => ['nextcloud' => ['@attributes' => ['min-version' => '34', 'max-version' => '36']]],
		]);
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->tempManager->method('getTemporaryFile')->willReturnCallback(function (): string {
			$path = tempnam(sys_get_temp_dir(), 'apppackage');
			$this->tempFiles[] = $path;
			return $path;
		});
		$this->service = new AppPackageService($this->manifestService, $appManager, $this->tempManager);
	}

	protected function tearDown(): void {
		foreach ($this->tempFiles as $path) {
			@unlink($path);
		}
	}

	public function testTheAppCarriesItsIdNameVersionAndTheManifest(): void {
		$manifest = $this->manifest('projects-crm', 'Projects & Clients', 'Tracks projects');
		$this->manifestService->expects($this->once())->method('export')->with(7, 'alice')->willReturn($manifest);

		$package = $this->service->generate(7, 'alice', '1.2.0');

		$this->assertSame('tables_app_projects_crm-1.2.0.zip', $package['fileName']);
		$files = $this->unzip($package['content']);
		$this->assertSame([
			'tables_app_projects_crm/appinfo/info.xml',
			'tables_app_projects_crm/appinfo/manifest.json',
			'tables_app_projects_crm/appinfo/routes.php',
			'tables_app_projects_crm/lib/Controller/PageController.php',
			'tables_app_projects_crm/lib/Migration/ImportManifest.php',
		], array_keys($files));
		$this->assertSame($manifest, json_decode($files['tables_app_projects_crm/appinfo/manifest.json'], true));

		$info = simplexml_load_string($files['tables_app_projects_crm/appinfo/info.xml']);
		$this->assertNotFalse($info);
		$this->assertSame('tables_app_projects_crm', (string)$info->id);
		$this->assertSame('Projects & Clients', (string)$info->name);
		$this->assertSame('Tracks projects', (string)$info->summary);
		$this->assertSame('1.2.0', (string)$info->version);
		$this->assertSame('TablesAppProjectsCrm', (string)$info->namespace);
		$this->assertSame('alice', (string)$info->author);
		$this->assertSame('34', (string)$info->dependencies->nextcloud['min-version']);
		$this->assertSame('36', (string)$info->dependencies->nextcloud['max-version']);
		$this->assertSame('OCA\\TablesAppProjectsCrm\\Migration\\ImportManifest', (string)$info->{'repair-steps'}->install->step);
		$this->assertSame('OCA\\TablesAppProjectsCrm\\Migration\\ImportManifest', (string)$info->{'repair-steps'}->{'post-migration'}->step);

		$this->assertSame('Projects & Clients', (string)$info->navigations->navigation->name);
		$this->assertSame('tables_app_projects_crm.page.index', (string)$info->navigations->navigation->route);
		$this->assertStringContainsString("->page('tables_app_projects_crm')", $files['tables_app_projects_crm/lib/Controller/PageController.php']);

		$repairStep = $files['tables_app_projects_crm/lib/Migration/ImportManifest.php'];
		$this->assertStringContainsString('namespace OCA\\TablesAppProjectsCrm\\Migration;', $repairStep);
		$this->assertStringContainsString("installOrUpdate('tables_app_projects_crm', \$manifest)", $repairStep);
		$this->assertStringNotContainsString('{{', $repairStep);
	}

	public function testAnApplicationWithoutDescriptionIsSummarisedByItsName(): void {
		$this->manifestService->method('export')->willReturn($this->manifest('crm', 'CRM', ''));

		$files = $this->unzip($this->service->generate(7, 'alice', '1.0.0')['content']);

		$info = simplexml_load_string($files['tables_app_crm/appinfo/info.xml']);
		$this->assertNotFalse($info);
		$this->assertSame('CRM', (string)$info->summary);
	}

	public function testAVersionThatIsNotMajorMinorPatchIsRefusedBeforeAnythingIsRead(): void {
		$this->manifestService->expects($this->never())->method('export');

		$this->expectException(InvalidArgumentException::class);
		$this->service->generate(7, 'alice', '1.0');
	}

	public function testAUserWhoMayNotManageTheApplicationGetsNoPackage(): void {
		$this->manifestService->method('export')->willThrowException(new PermissionError('no manage right'));
		$this->tempManager->expects($this->never())->method('getTemporaryFile');

		$this->expectException(PermissionError::class);
		$this->service->generate(7, 'reader', '1.0.0');
	}

	/**
	 * @return array<string, mixed>
	 */
	private function manifest(string $slug, string $name, string $description): array {
		return [
			'format' => 'nextcloud-tables-application',
			'formatVersion' => 1,
			'application' => ['slug' => $slug, 'name' => $name, 'icon' => 'folder', 'description' => $description],
			'tables' => [],
		];
	}

	/**
	 * @return array<string, string> content by path inside the ZIP
	 */
	private function unzip(string $content): array {
		$path = tempnam(sys_get_temp_dir(), 'apppackage');
		$this->tempFiles[] = $path;
		file_put_contents($path, $content);
		$zip = new ZipArchive();
		$this->assertTrue($zip->open($path));
		$files = [];
		for ($index = 0; $index < $zip->numFiles; $index++) {
			$name = (string)$zip->getNameIndex($index);
			$files[$name] = (string)$zip->getFromName($name);
		}
		$zip->close();
		ksort($files);
		return $files;
	}
}
