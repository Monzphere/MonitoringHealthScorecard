<?php declare(strict_types = 0);

require_once dirname(__FILE__).'/../../../include/defines.inc.php';

$summary = $data['summary'] ?? null;
$error = $data['error'] ?? null;

$controls = (new CList())
	->addItem(
		(new CButton('mnz-mhs-refresh', _('Rescan')))
			->addClass(ZBX_STYLE_BTN_ALT)
			->setAttribute('onclick', 'location.reload();')
	);

$html_page = (new CHtmlPage())
	->setTitle(_('Monitoring Health Scorecard'))
	->setDocUrl('')
	->setControls(
		(new CTag('nav', true, $controls))->setAttribute('aria-label', _('Content controls'))
	);

$wrapper = (new CDiv())->addClass('mnz-mhs');

$fmt = static function ($n): string {
	return number_format((int) $n, 0, '.', ' ');
};

$stat = static function ($num, string $label): CDiv {
	return (new CDiv([
		(new CSpan($num))->addClass('mnz-mhs-stat-num'),
		(new CSpan($label))->addClass('mnz-mhs-stat-label')
	]))->addClass('mnz-mhs-stat');
};

if ($error !== null) {
	$wrapper->addItem(
		(new CDiv([
			(new CTag('strong', true, _('Could not compute the scorecard'))),
			(new CDiv($error))->addClass('mnz-mhs-error-msg')
		]))->addClass('mnz-mhs-error')
	);
}
elseif ($summary === null) {
	$wrapper->addItem((new CDiv(_('No data.')))->addClass('mnz-mhs-error'));
}
else {
	$score = (int) $summary['score'];
	$grade = $summary['grade'];
	$totals = $summary['totals'];

	$ring = (new CDiv([
		(new CDiv($grade))->addClass('mnz-mhs-grade'),
		(new CDiv([
			(new CSpan($score))->addClass('mnz-mhs-score-num'),
			(new CSpan('/100'))->addClass('mnz-mhs-score-max')
		]))->addClass('mnz-mhs-score')
	]))
		->addClass('mnz-mhs-ring')
		->addClass('mnz-mhs-grade--'.$grade)
		->setAttribute('data-score', (string) $score);

	$hero = (new CDiv([
		$ring,
		(new CDiv([
			(new CDiv($summary['verdict']))->addClass('mnz-mhs-verdict'),
			(new CDiv([
				$stat($fmt($totals['hosts']), _('monitored hosts')),
				$stat($fmt($totals['items']), _('enabled items')),
				$stat($fmt($totals['polled_items']), _('polled items'))
			]))->addClass('mnz-mhs-hero-stats')
		]))->addClass('mnz-mhs-hero-text')
	]))->addClass('mnz-mhs-hero');

	$wrapper->addItem($hero);

	$matrix = (new CDiv())->addClass('mnz-mhs-matrix');
	foreach ($summary['categories'] as $key => $cat) {
		$count = (int) $cat['count'];
		$evaluated = (bool) $cat['evaluated'];
		$weight = (int) $cat['weight'];
		$penalty = (float) $cat['penalty'];

		if (!$evaluated) {
			$rag = 'na';
		}
		elseif ($count === 0) {
			$rag = 'green';
		}
		elseif ($penalty >= $weight * 0.5) {
			$rag = 'red';
		}
		else {
			$rag = 'amber';
		}

		$bar = (new CDiv(
			(new CDiv())
				->addClass('mnz-mhs-bar-fill')
				->addStyle('width:'.min(100, (float) $cat['pct']).'%;')
		))->addClass('mnz-mhs-bar');

		$card = (new CDiv([
			(new CDiv($cat['label']))->addClass('mnz-mhs-cat-label'),
			(new CDiv($evaluated ? $fmt($count) : '—'))->addClass('mnz-mhs-cat-count'),
			(new CDiv($evaluated
				? $cat['pct'].'% '._('of').' '.$fmt($cat['total'])
				: _('Skipped (too many items)')
			))->addClass('mnz-mhs-cat-pct'),
			$bar
		]))
			->addClass('mnz-mhs-cat')
			->addClass('mnz-mhs-cat--'.$rag)
			->setAttribute('title', $cat['description']);

		if ($evaluated && $count > 0) {
			$card
				->addClass('mnz-mhs-cat--clickable')
				->setAttribute('data-category', $key)
				->setAttribute('role', 'button')
				->setAttribute('tabindex', '0');
		}

		$matrix->addItem($card);
	}
	$wrapper->addItem($matrix);

	$wrapper->addItem(
		(new CDiv([
			(new CDiv([
				(new CSpan())->setId('mnz-mhs-drill-title'),
				(new CSimpleButton(_('Close')))
					->addClass(ZBX_STYLE_BTN_ALT)
					->setId('mnz-mhs-drill-close')
			]))->addClass('mnz-mhs-drill-head'),
			(new CDiv())->setId('mnz-mhs-drill-body')->addClass('mnz-mhs-drill-body')
		]))->setId('mnz-mhs-drill')->addClass('mnz-mhs-drill')->addStyle('display:none;')
	);

	$cats = $summary['categories'];
	$wrapper->addItem(
		(new CTag('details', true, [
			new CTag('summary', true, _('How is this grade computed?')),
			(new CDiv([
				new CTag('p', true, _('The score starts at 100 and loses points per category, proportional to how many objects are affected, capped at each category weight:')),
				new CTag('ul', true, [
					new CTag('li', true, $cats['unsupported']['label'].' — '._('weight').' '.(int) $cats['unsupported']['weight']),
					new CTag('li', true, $cats['stale']['label'].' — '._('weight').' '.(int) $cats['stale']['weight']),
					new CTag('li', true, $cats['blind']['label'].' — '._('weight').' '.(int) $cats['blind']['weight']),
					new CTag('li', true, $cats['never_alerted']['label'].' — '._('weight').' '.(int) $cats['never_alerted']['weight'])
				]),
				new CTag('p', true, _('Stale detection is conservative: only polled items with a plain numeric interval that were collecting and stopped (for more than 3x their interval) are counted. Trapper, dependent, SNMP-trap, internal and calculated items, and macro/flexible intervals, are never flagged.'))
			]))->addClass('mnz-mhs-help-body')
		]))->addClass('mnz-mhs-help')
	);
}

$wrapper->addItem((new CDiv('Developed by MonZphere'))->addClass('mnz-module-footer'));

$html_page->addItem($wrapper);

ob_start();
include dirname(__FILE__).'/js/monitoring.scorecard.js.php';
$html_page->addItem(new CScriptTag(ob_get_clean()));

$html_page->addItem(
	(new CScriptTag('mnz_scorecard.init('.json_encode([
		'has_summary' => ($summary !== null),
		'csrf_token' => CCsrfTokenHelper::get('monitoring.scorecard.disable')
	]).');'))
		->setOnDocumentReady()
);

$html_page->show();
