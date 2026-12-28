<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Model\RowDataInput;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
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
		private readonly ColumnMapper $columnMapper,
		private readonly PageService $pageService,
		private readonly RowService $rowService,
		private readonly ShareService $shareService,
		private readonly IAppConfig $appConfig,
	) {
	}

	public function isEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::CONFIG_KEY, false);
	}

	/**
	 * Shares a form page of an application by link, for submitting only.
	 *
	 * @throws NotFoundError when public forms are off, or the page is no form page of the application
	 * @throws BadRequestError when the form lists a column a visitor may not fill
	 * @throws PermissionError when link sharing is not allowed
	 * @throws InternalError
	 * @throws Exception
	 */
	public function share(int $contextId, int $pageId, ?string $password): Share {
		if (!$this->isEnabled()) {
			throw new NotFoundError('Public forms are turned off');
		}
		$page = $this->pageService->find($contextId, $pageId);
		if ($page['pageType'] !== Page::TYPE_FORM) {
			throw new NotFoundError('Page ' . $pageId . ' is not a form page');
		}
		$this->assertPublicColumns($this->pageMapper->findById($pageId)->getFormConfig());
		return $this->shareService->createFormLinkShare($pageId, $password);
	}

	/**
	 * Creates the row the visitor sent. Only the columns the form lists are taken;
	 * any other key is refused.
	 *
	 * @param array<array-key, mixed> $data Cell values keyed by column id
	 * @throws NotFoundError when public forms are off, or the share is not one of a form page
	 * @throws PermissionError when the share does not allow submitting
	 * @throws BadRequestError when the data names a column the form does not list, or the form lists a column a visitor may not fill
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

		$formColumns = $this->assertPublicColumns($formJson);
		$rowData = new RowDataInput();
		foreach ($data as $columnId => $value) {
			if (!in_array((int)$columnId, $formColumns, true)) {
				throw new BadRequestError('Column ' . $columnId . ' is not part of this form');
			}
			$rowData->add((int)$columnId, $value);
		}

		$this->rowService->create($tableId, null, $rowData);
	}

	/**
	 * The form's column ids, refused when one of them points at other rows or other
	 * places: a visitor has no user to check access to a relation's rows or a link's target.
	 *
	 * @return list<int>
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function assertPublicColumns(?string $formJson): array {
		if ($formJson === null) {
			throw new BadRequestError('The page has no form');
		}
		$columnIds = FormConfig::fromJson($formJson)->getColumnIds();
		foreach ($this->columnMapper->findAll($columnIds) as $column) {
			if ($column->getType() === Column::TYPE_RELATION
				|| ($column->getType() === Column::TYPE_TEXT && $column->getSubtype() === Column::SUBTYPE_TEXT_LINK)) {
				throw new BadRequestError('Column ' . $column->getId() . ' cannot be on a public form');
			}
		}
		return $columnIds;
	}
}
