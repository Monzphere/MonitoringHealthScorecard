<?php declare(strict_types = 0);

namespace Modules\MonitoringHealthScorecard\Actions;

use API;
use CController;
use CRoleHelper;

class CControllerMonitoringScorecardDisable extends CController {

	protected function checkInput(): bool {
		$fields = [
			'itemids' => 'required|array_id'
		];
		return $this->validateInput($fields);
	}

	protected function checkPermissions(): bool {
		return $this->checkAccess(CRoleHelper::UI_CONFIGURATION_HOSTS);
	}

	protected function doAction(): void {
		header('Content-Type: application/json');

		try {
			$requested = array_values(array_unique(array_map('strval', $this->getInput('itemids'))));

			$items = API::Item()->get([
				'output' => ['itemid', 'name', 'status', 'templateid', 'flags'],
				'itemids' => $requested,
				'webitems' => false,
				'editable' => true,
				'preservekeys' => true
			]);

			$to_disable = [];
			$skipped = ['no_permission' => 0, 'templated' => 0, 'discovered' => 0, 'already_disabled' => 0];

			foreach ($requested as $itemid) {
				if (!array_key_exists($itemid, $items)) {
					$skipped['no_permission']++;
					continue;
				}
				$item = $items[$itemid];
				if ((int) $item['templateid'] != 0) {
					$skipped['templated']++;
				}
				elseif ((int) $item['flags'] == ZBX_FLAG_DISCOVERY_CREATED) {
					$skipped['discovered']++;
				}
				elseif ((int) $item['status'] == ITEM_STATUS_DISABLED) {
					$skipped['already_disabled']++;
				}
				else {
					$to_disable[] = ['itemid' => $itemid, 'status' => ITEM_STATUS_DISABLED];
				}
			}

			$disabled = 0;
			if ($to_disable) {
				$result = API::Item()->update($to_disable);
				$disabled = isset($result['itemids']) ? count($result['itemids']) : count($to_disable);
			}

			echo json_encode([
				'success' => true,
				'disabled' => $disabled,
				'requested' => count($requested),
				'skipped' => array_filter($skipped)
			]);
		}
		catch (\Throwable $e) {
			echo json_encode([
				'success' => false,
				'error' => ['title' => _('Could not disable items'), 'message' => $e->getMessage()]
			]);
		}

		exit;
	}
}
