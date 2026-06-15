<?php declare(strict_types = 0);

namespace Modules\MonitoringHealthScorecard\Actions;

use CController;
use CRoleHelper;

class CControllerMonitoringScorecardData extends CController {

	protected function init(): void {
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		$fields = [
			'category' => 'required|in unsupported,stale,blind,never_alerted'
		];
		return $this->validateInput($fields);
	}

	protected function checkPermissions(): bool {
		return $this->checkAccess(CRoleHelper::UI_MONITORING_HOSTS);
	}

	protected function doAction(): void {
		header('Content-Type: application/json');

		try {
			$category = $this->getInput('category');
			$engine = new ScorecardEngine();
			$rows = $engine->getCategoryDetail($category);

			echo json_encode([
				'success' => true,
				'data' => [
					'category' => $category,
					'rows' => $rows,
					'truncated' => count($rows) >= ScorecardEngine::DRILLDOWN_LIMIT
				]
			]);
		}
		catch (\Throwable $e) {
			echo json_encode([
				'success' => false,
				'error' => ['title' => _('Error'), 'message' => $e->getMessage()]
			]);
		}

		exit;
	}
}
