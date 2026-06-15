<?php declare(strict_types = 0);

namespace Modules\MonitoringHealthScorecard\Actions;

use CController;
use CControllerResponseData;
use CRoleHelper;
use CWebUser;

class CControllerMonitoringScorecardView extends CController {

	protected function init(): void {
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		return $this->validateInput([]);
	}

	protected function checkPermissions(): bool {
		return $this->checkAccess(CRoleHelper::UI_MONITORING_HOSTS);
	}

	protected function doAction(): void {
		$data = [
			'summary' => null,
			'error' => null,
			'user' => ['debug_mode' => CWebUser::$data['debug_mode'] ?? 0]
		];

		try {
			$engine = new ScorecardEngine();
			$data['summary'] = $engine->computeSummary();
		}
		catch (\Throwable $e) {
			$data['error'] = $e->getMessage();
		}

		$response = new CControllerResponseData($data);
		$response->setTitle(_('Monitoring Health Scorecard'));
		$this->setResponse($response);
	}
}
