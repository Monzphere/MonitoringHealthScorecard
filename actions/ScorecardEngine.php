<?php declare(strict_types = 0);

namespace Modules\MonitoringHealthScorecard\Actions;

use API;

class ScorecardEngine {

	const POLLED_TYPES = [
		ITEM_TYPE_ZABBIX,
		ITEM_TYPE_SIMPLE,
		ITEM_TYPE_ZABBIX_ACTIVE,
		ITEM_TYPE_EXTERNAL,
		ITEM_TYPE_DB_MONITOR,
		ITEM_TYPE_IPMI,
		ITEM_TYPE_SSH,
		ITEM_TYPE_TELNET,
		ITEM_TYPE_JMX,
		ITEM_TYPE_HTTPAGENT,
		ITEM_TYPE_SNMP,
		ITEM_TYPE_SCRIPT
	];

	const STALE_MULTIPLIER = 3;
	const STALE_FLOOR = 1800;

	const STALE_CHUNK = 2000;
	const MAX_POLLED_FOR_STALE = 20000;

	const HOST_LIST_CAP = 30000;

	const NEVER_SCAN_PAGE = 2000;
	const NEVER_SCAN_CAP = 40000;

	const DRILLDOWN_LIMIT = 500;

	const W_UNSUPPORTED = 25;
	const W_STALE = 25;
	const W_BLIND = 30;
	const W_NEVER_ALERTED = 20;

	const OFFENDER_SAMPLE = 8;

	public function computeSummary(): array {
		$total_hosts = $this->count(API::Host(), ['monitored_hosts' => true]);
		$hosts_with_triggers = $this->count(API::Host(), [
			'monitored_hosts' => true,
			'with_monitored_triggers' => true
		]);
		$blind_count = max(0, $total_hosts - $hosts_with_triggers);

		$total_items = $this->count(API::Item(), ['monitored' => true, 'webitems' => false]);
		$unsupported_count = $this->count(API::Item(), [
			'monitored' => true, 'webitems' => false,
			'filter' => ['state' => ITEM_STATE_NOTSUPPORTED]
		]);
		$supported_count = max(0, $total_items - $unsupported_count);
		$supported_with_triggers = $this->count(API::Item(), [
			'monitored' => true, 'webitems' => false, 'with_triggers' => true,
			'filter' => ['state' => ITEM_STATE_NORMAL]
		]);
		$never_count = max(0, $supported_count - $supported_with_triggers);

		$polled_count = $this->count(API::Item(), [
			'monitored' => true, 'webitems' => false,
			'filter' => ['state' => ITEM_STATE_NORMAL, 'type' => self::POLLED_TYPES]
		]);

		$stale_result = $this->scanStale($polled_count);
		$stale_count = $stale_result['count'];
		$stale_evaluated = $stale_result['evaluated'];

		$pen_unsupported = $this->penalty($unsupported_count, $total_items, self::W_UNSUPPORTED);
		$pen_stale = $stale_evaluated ? $this->penalty($stale_count, max(1, $polled_count), self::W_STALE) : 0.0;
		$pen_blind = $this->penalty($blind_count, $total_hosts, self::W_BLIND);
		$pen_never = $this->penalty($never_count, max(1, $supported_count), self::W_NEVER_ALERTED);

		$score = (int) round(max(0, 100 - ($pen_unsupported + $pen_stale + $pen_blind + $pen_never)));

		return [
			'score' => $score,
			'grade' => $this->grade($score),
			'verdict' => $this->verdict($unsupported_count, $stale_count, $blind_count, $never_count, $stale_evaluated),
			'totals' => [
				'hosts' => $total_hosts,
				'items' => $total_items,
				'supported_items' => $supported_count,
				'polled_items' => $polled_count
			],
			'categories' => [
				'unsupported' => [
					'label' => _('Unsupported items'),
					'count' => $unsupported_count,
					'total' => $total_items,
					'pct' => $this->pct($unsupported_count, $total_items),
					'weight' => self::W_UNSUPPORTED,
					'penalty' => round($pen_unsupported, 1),
					'evaluated' => true,
					'description' => _('Items in an error state - collection is broken.'),
					'offenders' => []
				],
				'stale' => [
					'label' => _('Stale items'),
					'count' => $stale_count,
					'total' => $polled_count,
					'pct' => $stale_evaluated ? $this->pct($stale_count, $polled_count) : 0,
					'weight' => self::W_STALE,
					'penalty' => round($pen_stale, 1),
					'evaluated' => $stale_evaluated,
					'description' => _('Polled items that were collecting and silently stopped.'),
					'offenders' => []
				],
				'blind' => [
					'label' => _('Blind hosts'),
					'count' => $blind_count,
					'total' => $total_hosts,
					'pct' => $this->pct($blind_count, $total_hosts),
					'weight' => self::W_BLIND,
					'penalty' => round($pen_blind, 1),
					'evaluated' => true,
					'description' => _('Monitored hosts with no enabled trigger - nothing can alert.'),
					'offenders' => []
				],
				'never_alerted' => [
					'label' => _('Never-alerted items'),
					'count' => $never_count,
					'total' => $supported_count,
					'pct' => $this->pct($never_count, $supported_count),
					'weight' => self::W_NEVER_ALERTED,
					'penalty' => round($pen_never, 1),
					'evaluated' => true,
					'description' => _('Collected items no enabled trigger watches (info or coverage gap).'),
					'offenders' => []
				]
			]
		];
	}

	public function getCategoryDetail(string $category): array {
		switch ($category) {
			case 'unsupported':
				return $this->unsupportedOffenders(self::DRILLDOWN_LIMIT);

			case 'blind':
				return $this->blindOffenders($this->count(API::Host(), ['monitored_hosts' => true]), self::DRILLDOWN_LIMIT);

			case 'never_alerted':
				return $this->neverAlertedScan(self::DRILLDOWN_LIMIT);

			case 'stale':
				$polled = $this->count(API::Item(), [
					'monitored' => true, 'webitems' => false,
					'filter' => ['state' => ITEM_STATE_NORMAL, 'type' => self::POLLED_TYPES]
				]);
				$res = $this->scanStale($polled, self::DRILLDOWN_LIMIT);
				return $this->resolveItemNames($res['sample'], true);
		}

		return [];
	}

	private function scanStale(int $polled_count, int $sample_limit = self::OFFENDER_SAMPLE): array {
		if ($polled_count <= 0) {
			return ['count' => 0, 'evaluated' => true, 'sample' => []];
		}
		if ($polled_count > self::MAX_POLLED_FOR_STALE) {
			return ['count' => 0, 'evaluated' => false, 'sample' => []];
		}

		$ids = array_keys(API::Item()->get([
			'output' => ['itemid'],
			'monitored' => true,
			'webitems' => false,
			'filter' => ['state' => ITEM_STATE_NORMAL, 'type' => self::POLLED_TYPES],
			'preservekeys' => true
		]));

		$now = time();
		$count = 0;
		$sample = [];

		foreach (array_chunk($ids, self::STALE_CHUNK) as $chunk_ids) {
			$chunk = API::Item()->get([
				'output' => ['itemid', 'delay', 'lastclock'],
				'itemids' => $chunk_ids,
				'preservekeys' => true
			]);
			foreach ($chunk as $itemid => $item) {
				$delay = $this->plainDelaySeconds($item);
				if ($delay === null) {
					continue;
				}
				$last = (int) ($item['lastclock'] ?? 0);
				if ($last <= 0) {
					continue;
				}
				$threshold = max(self::STALE_FLOOR, self::STALE_MULTIPLIER * $delay);
				if (($now - $last) > $threshold) {
					$count++;
					if (count($sample) < $sample_limit) {
						$sample[$itemid] = ['itemid' => (string) $itemid, 'age' => $now - $last];
					}
				}
			}
			unset($chunk);
		}

		return ['count' => $count, 'evaluated' => true, 'sample' => $sample];
	}

	private function unsupportedOffenders(int $limit): array {
		$items = API::Item()->get([
			'output' => ['itemid', 'hostid', 'name', 'key_', 'error', 'templateid', 'flags'],
			'selectHosts' => ['name'],
			'selectDiscoveryRule' => ['itemid'],
			'monitored' => true,
			'webitems' => false,
			'filter' => ['state' => ITEM_STATE_NOTSUPPORTED],
			'sortfield' => 'name',
			'limit' => $limit
		]);
		return $this->itemRows($items, true);
	}

	private function blindOffenders(int $total_hosts, int $limit): array {
		if ($total_hosts > self::HOST_LIST_CAP) {
			return [];
		}
		$monitored = API::Host()->get([
			'output' => ['hostid', 'name'],
			'monitored_hosts' => true,
			'preservekeys' => true
		]);
		$with = API::Host()->get([
			'output' => ['hostid'],
			'monitored_hosts' => true,
			'with_monitored_triggers' => true,
			'preservekeys' => true
		]);
		$rows = [];
		foreach ($monitored as $hostid => $host) {
			if (!isset($with[$hostid])) {
				$rows[] = ['hostid' => (string) $hostid, 'name' => $host['name']];
				if (count($rows) >= $limit) {
					break;
				}
			}
		}
		return $rows;
	}

	private function neverAlertedScan(int $limit): array {
		$ids = array_keys(API::Item()->get([
			'output' => ['itemid'],
			'monitored' => true,
			'webitems' => false,
			'filter' => ['state' => ITEM_STATE_NORMAL],
			'sortfield' => 'itemid',
			'sortorder' => 'ASC',
			'limit' => self::NEVER_SCAN_CAP,
			'preservekeys' => true
		]));
		if (empty($ids)) {
			return [];
		}

		$without = [];
		foreach (array_chunk($ids, self::NEVER_SCAN_PAGE) as $chunk_ids) {
			$with = API::Item()->get([
				'output' => ['itemid'],
				'itemids' => $chunk_ids,
				'with_triggers' => true,
				'preservekeys' => true
			]);
			foreach ($chunk_ids as $id) {
				if (!isset($with[$id])) {
					$without[] = $id;
					if (count($without) >= $limit) {
						break 2;
					}
				}
			}
			unset($with);
		}
		if (empty($without)) {
			return [];
		}

		$items = API::Item()->get([
			'output' => ['itemid', 'hostid', 'name', 'key_'],
			'selectHosts' => ['name'],
			'itemids' => $without,
			'preservekeys' => true
		]);
		$rows = [];
		foreach ($without as $id) {
			if (!isset($items[$id])) {
				continue;
			}
			$item = $items[$id];
			$rows[] = [
				'itemid' => (string) $item['itemid'],
				'hostid' => (string) $item['hostid'],
				'name' => $item['name'],
				'host' => $item['hosts'][0]['name'] ?? '',
				'key_' => $item['key_']
			];
		}
		return $rows;
	}

	private function resolveItemNames(array $sample, bool $with_age): array {
		if (empty($sample)) {
			return [];
		}
		$ids = array_column($sample, 'itemid');
		$items = API::Item()->get([
			'output' => ['itemid', 'hostid', 'name', 'key_', 'templateid', 'flags'],
			'selectHosts' => ['name'],
			'selectDiscoveryRule' => ['itemid'],
			'itemids' => $ids,
			'preservekeys' => true
		]);
		$rows = [];
		foreach ($sample as $s) {
			$id = $s['itemid'];
			if (!isset($items[$id])) {
				continue;
			}
			$item = $items[$id];
			$row = [
				'itemid' => (string) $item['itemid'],
				'hostid' => (string) $item['hostid'],
				'name' => $item['name'],
				'host' => $item['hosts'][0]['name'] ?? '',
				'key_' => $item['key_']
			] + $this->classify($item);
			if ($with_age && isset($s['age'])) {
				$row['age'] = (int) $s['age'];
			}
			$rows[] = $row;
		}
		return $rows;
	}

	private function count($service, array $options): int {
		return (int) $service->get(['countOutput' => true] + $options);
	}

	private function plainDelaySeconds(array $item): ?int {
		$delay = trim((string) ($item['delay'] ?? ''));
		if ($delay === '' || strpos($delay, ';') !== false || strpos($delay, '{') !== false) {
			return null;
		}
		$seconds = timeUnitToSeconds($delay);
		if ($seconds === null || (int) $seconds <= 0) {
			return null;
		}
		return (int) $seconds;
	}

	private function penalty(int $count, int $total, int $weight): float {
		if ($total <= 0 || $count <= 0) {
			return 0.0;
		}
		return min((float) $weight, $weight * ($count / $total));
	}

	private function pct(int $count, int $total): float {
		return $total > 0 ? round(100 * $count / $total, 1) : 0.0;
	}

	private function grade(int $score): string {
		if ($score >= 90) return 'A';
		if ($score >= 80) return 'B';
		if ($score >= 70) return 'C';
		if ($score >= 60) return 'D';
		return 'F';
	}

	private function verdict(int $unsupported, int $stale, int $blind, int $never, bool $stale_evaluated): string {
		$problems = ($unsupported > 0 ? 1 : 0)
			+ ($stale_evaluated && $stale > 0 ? 1 : 0)
			+ ($blind > 0 ? 1 : 0)
			+ ($never > 0 ? 1 : 0);

		if ($problems === 0) {
			return _('Your monitoring is healthy — nothing rotting.');
		}

		$checks = $stale_evaluated ? 4 : 3;
		return _s('Problems found in %1$d of %2$d data-quality checks.', $problems, $checks);
	}

	private function itemRows(array $items, bool $with_error): array {
		$rows = [];
		foreach ($items as $item) {
			$row = [
				'itemid' => (string) ($item['itemid'] ?? ''),
				'hostid' => (string) ($item['hostid'] ?? ''),
				'name' => $item['name'] ?? '',
				'host' => $item['hosts'][0]['name'] ?? '',
				'key_' => $item['key_'] ?? ''
			] + $this->classify($item);
			if ($with_error) {
				$row['error'] = $item['error'] ?? '';
			}
			$rows[] = $row;
		}
		return $rows;
	}

	private function classify(array $item): array {
		if ((int) ($item['flags'] ?? 0) == ZBX_FLAG_DISCOVERY_CREATED) {
			return ['kind' => 'discovery', 'lldid' => (string) ($item['discoveryRule']['itemid'] ?? '')];
		}
		if ((int) ($item['templateid'] ?? 0) != 0) {
			return ['kind' => 'template', 'lldid' => ''];
		}
		return ['kind' => 'host', 'lldid' => ''];
	}
}
