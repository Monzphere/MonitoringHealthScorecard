<?php declare(strict_types = 0);

namespace Modules\MonitoringHealthScorecard;

use APP;
use CMenuItem;
use CWebUser;
use Zabbix\Core\CModule;

class Module extends CModule {

	public function init(): void {
		if (CWebUser::getType() < USER_TYPE_ZABBIX_ADMIN) {
			return;
		}

		APP::Component()->get('menu.main')
			->findOrAdd(_('Monitoring'))
			->getSubmenu()
				->add(
					(new CMenuItem(_('MHS')))
						->setAction('monitoring.scorecard.view')
						->setTitle(_('Monitoring Health Scorecard'))
				);
	}
}
