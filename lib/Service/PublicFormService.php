<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Model\RowDataInput;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;

/**
 * Creates one row from a public link share of a form page. The share allows
 * submitting only: it never reads, changes or deletes rows.
 */
class PublicFormService {
	public const SHARE_NODE_TYPE = 'page';
	public const CONFIG_KEY = 'public_forms_enabled';

	public function __construct(
		private readonly PageMapper $pageMapper,
		private readonly PageService $pageService,
		private readonly RowService $rowService,
		private readonly IAppConfig $appConfig,
	) {
	}

	public function isEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::CONFIG_KEY, false);
	}

	/**
	 * Creates the row the visitor sent. Only the columns the form lists are taken;
	 * any other key is refused.
	 *
	 * @param array<array-key, mixed> $data Cell values keyed by column id
	 * @throws NotFoundError when public forms are off, or the share is not one of a form page
	 * @throws PermissionError when the share does not allow submitting
	 * @throws BadRequestError when the data names a column the form does not list
	 */
	public function submit(Share $share, array $data): void {
		if (!$this->isEnabled() || $share->getNodeType() !== self::SHARE_NODE_TYPE) {
			throw new NotFoundError('No public form for this link');
		}
		if (!$share->getPermissionCreate()) {
			throw new PermissionError('This link does not allow submitting');
		}

		try {
			$page = $this->pageMapper->findById($share->getNodeId());
		} catch (DoesNotExistException) {
			throw new NotFoundError('No public form for this link');
		}
		$formJson = $page->getFormConfig();
		$nodeRelId = $page->getNodeRelId();
		if ($page->getPageType() !== Page::TYPE_FORM || $formJson === null || $nodeRelId === null) {
			throw new NotFoundError('No public form for this link');
		}
		$tableId = $this->pageService->assertTableNodeOfApplication($page->getContextId(), $nodeRelId);

		$formColumns = FormConfig::fromJson($formJson)->getColumnIds();
		$rowData = new RowDataInput();
		foreach ($data as $columnId => $value) {
			if (!in_array((int)$columnId, $formColumns, true)) {
				throw new BadRequestError('Column ' . $columnId . ' is not part of this form');
			}
			$rowData->add((int)$columnId, $value);
		}

		$this->rowService->create($tableId, null, $rowData);
	}
}
