<?php declare(strict_types = 0); ?>
window.mnz_scorecard = (function() {
	'use strict';

	let csrf = '';

	const STR = {
		loading: <?= json_encode(_('Loading...')) ?>,
		error: <?= json_encode(_('Could not load the list.')) ?>,
		empty: <?= json_encode(_('Nothing to show.')) ?>,
		host: <?= json_encode(_('Host')) ?>,
		item: <?= json_encode(_('Item')) ?>,
		key: <?= json_encode(_('Key')) ?>,
		error_col: <?= json_encode(_('Error')) ?>,
		age: <?= json_encode(_('Stale for')) ?>,
		truncated: <?= json_encode(_('Showing the first results only.')) ?>,
		disable: <?= json_encode(_('Disable selected')) ?>,
		disabling: <?= json_encode(_('Disabling...')) ?>,
		confirm: <?= json_encode(_('Disable the selected items? Collection stops until you re-enable them.')) ?>,
		selected: <?= json_encode(_('selected')) ?>,
		disabled_label: <?= json_encode(_('item(s) disabled.')) ?>,
		skipped_label: <?= json_encode(_('Skipped')) ?>,
		skip_templated: <?= json_encode(_('managed by a template')) ?>,
		skip_discovered: <?= json_encode(_('created by discovery')) ?>,
		skip_noperm: <?= json_encode(_('no permission')) ?>,
		skip_already: <?= json_encode(_('already disabled')) ?>,
		rescan_now: <?= json_encode(_('Rescan to update the grade')) ?>,
		disable_error: <?= json_encode(_('Could not disable the selected items.')) ?>,
		src_template: <?= json_encode(_('template')) ?>,
		src_discovery: <?= json_encode(_('discovered')) ?>,
		titles: {
			unsupported: <?= json_encode(_('Unsupported items')) ?>,
			stale: <?= json_encode(_('Stale items')) ?>,
			blind: <?= json_encode(_('Blind hosts')) ?>,
			never_alerted: <?= json_encode(_('Never-alerted items')) ?>
		}
	};

	function esc(s) {
		const d = document.createElement('div');
		d.textContent = (s === null || s === undefined) ? '' : String(s);
		return d.innerHTML;
	}

	function ageStr(seconds) {
		seconds = parseInt(seconds, 10) || 0;
		const d = Math.floor(seconds / 86400);
		const h = Math.floor((seconds % 86400) / 3600);
		const m = Math.floor((seconds % 3600) / 60);
		if (d > 0) return d + 'd ' + h + 'h';
		if (h > 0) return h + 'h ' + m + 'm';
		return m + 'm';
	}

	function latestUrl(hostid, name) {
		let url = 'zabbix.php?action=latest.view&filter_set=1&hostids%5B%5D=' + encodeURIComponent(hostid);
		if (name) {
			url += '&name=' + encodeURIComponent(name);
		}
		return url;
	}

	function itemConfigUrl(hostid, key) {
		let url = 'zabbix.php?action=item.list&context=host&filter_set=1&filter_hostids%5B%5D='
			+ encodeURIComponent(hostid);
		if (key) {
			url += '&filter_key=' + encodeURIComponent(key);
		}
		return url;
	}

	function triggersUrl(hostid) {
		return 'zabbix.php?action=trigger.list&context=host&filter_set=1&filter_hostids%5B%5D='
			+ encodeURIComponent(hostid);
	}

	function prototypeUrl(lldid) {
		return 'zabbix.php?action=item.prototype.list&context=host&parent_discoveryid='
			+ encodeURIComponent(lldid);
	}

	function itemFixUrl(category, r) {
		switch (category) {
			case 'unsupported':   return itemConfigUrl(r.hostid, r.key_);
			case 'never_alerted': return triggersUrl(r.hostid);
			case 'stale':
			default:              return latestUrl(r.hostid, r.name);
		}
	}

	function resolveUrl(category, r) {
		if (r.kind === 'discovery' && r.lldid) {
			return prototypeUrl(r.lldid);
		}
		if (r.kind === 'template') {
			return itemConfigUrl(r.hostid, r.key_);
		}
		return itemFixUrl(category, r);
	}

	function sourceTag(r) {
		if (r.kind === 'discovery') return ' <span class="mnz-mhs-src">' + esc(STR.src_discovery) + '</span>';
		if (r.kind === 'template') return ' <span class="mnz-mhs-src">' + esc(STR.src_template) + '</span>';
		return '';
	}

	function isActionable(category) {
		return category === 'unsupported' || category === 'stale';
	}

	function drawRing() {
		const ring = document.querySelector('.mnz-mhs-ring');
		if (!ring || ring.querySelector('svg')) return;

		const score = Math.max(0, Math.min(100, parseInt(ring.getAttribute('data-score'), 10) || 0));
		const size = 180, stroke = 14, r = (size - stroke) / 2, c = 2 * Math.PI * r;

		const svgNS = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS(svgNS, 'svg');
		svg.setAttribute('class', 'mnz-mhs-ring-svg');
		svg.setAttribute('viewBox', '0 0 ' + size + ' ' + size);

		const track = document.createElementNS(svgNS, 'circle');
		track.setAttribute('class', 'mnz-mhs-ring-track');
		track.setAttribute('cx', size / 2); track.setAttribute('cy', size / 2);
		track.setAttribute('r', r); track.setAttribute('fill', 'none');
		track.setAttribute('stroke-width', stroke);

		const prog = document.createElementNS(svgNS, 'circle');
		prog.setAttribute('class', 'mnz-mhs-ring-progress');
		prog.setAttribute('cx', size / 2); prog.setAttribute('cy', size / 2);
		prog.setAttribute('r', r); prog.setAttribute('fill', 'none');
		prog.setAttribute('stroke-width', stroke);
		prog.setAttribute('stroke-linecap', 'round');
		prog.setAttribute('stroke-dasharray', c);
		prog.setAttribute('stroke-dashoffset', c);
		prog.setAttribute('transform', 'rotate(-90 ' + (size / 2) + ' ' + (size / 2) + ')');

		svg.appendChild(track);
		svg.appendChild(prog);
		ring.insertBefore(svg, ring.firstChild);

		requestAnimationFrame(function() {
			setTimeout(function() {
				prog.style.transition = 'stroke-dashoffset 1.1s ease-out';
				prog.setAttribute('stroke-dashoffset', c * (1 - score / 100));
			}, 60);
		});
	}

	function renderRows(category, data) {
		const rows = data.rows || [];
		if (!rows.length) {
			return '<div class="mnz-mhs-drill-empty">' + esc(STR.empty) + '</div>';
		}

		const actionable = isActionable(category);
		const hasDisableable = actionable && rows.some(function(r) { return r.kind === 'host'; });
		let html = '';

		if (hasDisableable) {
			html += '<div class="mnz-mhs-actions">'
				+ '<button type="button" class="<?= ZBX_STYLE_BTN_ALT ?>" id="mnz-mhs-disable-btn" disabled>'
				+ esc(STR.disable) + '</button>'
				+ '<span class="mnz-mhs-sel-count" id="mnz-mhs-sel-count"></span>'
				+ '</div>';
		}

		html += '<table class="list-table mnz-mhs-table"><thead><tr>';
		if (hasDisableable) {
			html += '<th class="mnz-mhs-cb"><input type="checkbox" id="mnz-mhs-sel-all"></th>';
		}
		if (category === 'blind') {
			html += '<th>' + esc(STR.host) + '</th>';
		}
		else {
			html += '<th>' + esc(STR.host) + '</th><th>' + esc(STR.item) + '</th><th>' + esc(STR.key) + '</th>';
			if (category === 'unsupported') html += '<th>' + esc(STR.error_col) + '</th>';
			if (category === 'stale') html += '<th>' + esc(STR.age) + '</th>';
		}
		html += '</tr></thead><tbody>';

		rows.forEach(function(r) {
			html += '<tr>';
			if (hasDisableable) {
				html += '<td class="mnz-mhs-cb">'
					+ (r.kind === 'host'
						? '<input type="checkbox" class="mnz-mhs-row-cb" value="' + esc(r.itemid) + '">'
						: '')
					+ '</td>';
			}
			if (category === 'blind') {
				html += '<td><a href="' + esc(triggersUrl(r.hostid)) + '" target="_blank" rel="noopener">'
					+ esc(r.name) + '</a></td>';
			}
			else {
				const hostCell = r.hostid
					? '<a href="' + esc(latestUrl(r.hostid)) + '" target="_blank" rel="noopener">' + esc(r.host) + '</a>'
					: esc(r.host);
				html += '<td>' + hostCell + '</td>';
				const linkUrl = actionable ? resolveUrl(category, r) : itemFixUrl(category, r);
				const nameCell = r.hostid
					? '<a href="' + esc(linkUrl) + '" target="_blank" rel="noopener">' + esc(r.name) + '</a>' + sourceTag(r)
					: esc(r.name) + sourceTag(r);
				html += '<td>' + nameCell + '</td>';
				html += '<td><span class="mnz-mhs-key">' + esc(r.key_) + '</span></td>';
				if (category === 'unsupported') html += '<td class="mnz-mhs-err">' + esc(r.error) + '</td>';
				if (category === 'stale') html += '<td>' + esc(ageStr(r.age)) + '</td>';
			}
			html += '</tr>';
		});
		html += '</tbody></table>';
		if (data.truncated) {
			html += '<div class="mnz-mhs-drill-note">' + esc(STR.truncated) + '</div>';
		}
		return html;
	}

	function resultNotice(json) {
		const skipped = json.skipped || {};
		const skipParts = [];
		if (skipped.templated) skipParts.push(skipped.templated + ' ' + esc(STR.skip_templated));
		if (skipped.discovered) skipParts.push(skipped.discovered + ' ' + esc(STR.skip_discovered));
		if (skipped.no_permission) skipParts.push(skipped.no_permission + ' ' + esc(STR.skip_noperm));
		if (skipped.already_disabled) skipParts.push(skipped.already_disabled + ' ' + esc(STR.skip_already));

		let html = '<div class="mnz-mhs-result">';
		if (json.disabled > 0) {
			html += '<b>' + json.disabled + '</b> ' + esc(STR.disabled_label);
		}
		if (skipParts.length) {
			html += (json.disabled > 0 ? ' ' : '') + esc(STR.skipped_label) + ': ' + skipParts.join(', ') + '.';
		}
		if (json.disabled > 0) {
			html += ' <a href="#" id="mnz-mhs-rescan-now">' + esc(STR.rescan_now) + '</a>.';
		}
		html += '</div>';
		return html;
	}

	function disableItems(category, ids, btn) {
		btn.disabled = true;
		const orig = btn.textContent;
		btn.textContent = STR.disabling;

		const body = new URLSearchParams();
		body.append('_csrf_token', csrf);
		ids.forEach(function(id) { body.append('itemids[]', id); });

		fetch('zabbix.php?action=monitoring.scorecard.disable', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
				'X-Requested-With': 'XMLHttpRequest'
			},
			body: body.toString()
		})
			.then(function(resp) { return resp.json(); })
			.then(function(json) {
				if (!json || !json.success) {
					btn.disabled = false;
					btn.textContent = orig;
					const msg = (json && json.error && json.error.message) ? json.error.message : STR.disable_error;
					prependNotice('<div class="mnz-mhs-result">' + esc(msg) + '</div>');
					return;
				}
				loadDrill(category, resultNotice(json));
			})
			.catch(function() {
				btn.disabled = false;
				btn.textContent = orig;
				prependNotice('<div class="mnz-mhs-result">' + esc(STR.disable_error) + '</div>');
			});
	}

	function prependNotice(noticeHtml) {
		const body = document.getElementById('mnz-mhs-drill-body');
		if (!body) return;
		const existing = body.querySelector('.mnz-mhs-result');
		if (existing) existing.remove();
		body.insertAdjacentHTML('afterbegin', noticeHtml);
	}

	function wireDrill(category) {
		const rescan = document.getElementById('mnz-mhs-rescan-now');
		if (rescan) {
			rescan.addEventListener('click', function(e) { e.preventDefault(); location.reload(); });
		}

		if (!isActionable(category)) return;

		const selAll = document.getElementById('mnz-mhs-sel-all');
		const btn = document.getElementById('mnz-mhs-disable-btn');
		const boxes = Array.prototype.slice.call(document.querySelectorAll('.mnz-mhs-row-cb'));

		function refresh() {
			const n = boxes.filter(function(b) { return b.checked; }).length;
			if (btn) btn.disabled = (n === 0);
			const counter = document.getElementById('mnz-mhs-sel-count');
			if (counter) counter.textContent = n ? (n + ' ' + STR.selected) : '';
			if (selAll) selAll.checked = (n > 0 && n === boxes.length);
		}

		if (selAll) {
			selAll.addEventListener('change', function() {
				boxes.forEach(function(b) { b.checked = selAll.checked; });
				refresh();
			});
		}
		boxes.forEach(function(b) { b.addEventListener('change', refresh); });
		if (btn) {
			btn.addEventListener('click', function() {
				const ids = boxes.filter(function(b) { return b.checked; }).map(function(b) { return b.value; });
				if (!ids.length || !window.confirm(STR.confirm)) return;
				disableItems(category, ids, btn);
			});
		}
		refresh();
	}

	function loadDrill(category, noticeHtml) {
		const panel = document.getElementById('mnz-mhs-drill');
		const title = document.getElementById('mnz-mhs-drill-title');
		const body = document.getElementById('mnz-mhs-drill-body');
		if (!panel || !body) return;

		title.textContent = STR.titles[category] || category;
		body.innerHTML = '<div class="mnz-mhs-drill-loading">' + esc(STR.loading) + '</div>';
		panel.style.display = '';
		panel.scrollIntoView({behavior: 'smooth', block: 'nearest'});

		const url = 'zabbix.php?action=monitoring.scorecard.data&category=' + encodeURIComponent(category);
		fetch(url, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
			.then(function(resp) { return resp.json(); })
			.then(function(json) {
				if (!json || !json.success) {
					body.innerHTML = '<div class="mnz-mhs-drill-empty">' + esc(STR.error) + '</div>';
					return;
				}
				body.innerHTML = (noticeHtml || '') + renderRows(category, json.data);
				wireDrill(category);
			})
			.catch(function() {
				body.innerHTML = '<div class="mnz-mhs-drill-empty">' + esc(STR.error) + '</div>';
			});
	}

	function wire() {
		document.querySelectorAll('.mnz-mhs-cat--clickable').forEach(function(card) {
			const cat = card.getAttribute('data-category');
			card.addEventListener('click', function() { loadDrill(cat, ''); });
			card.addEventListener('keydown', function(e) {
				if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); loadDrill(cat, ''); }
			});
		});
		const close = document.getElementById('mnz-mhs-drill-close');
		if (close) {
			close.addEventListener('click', function() {
				document.getElementById('mnz-mhs-drill').style.display = 'none';
			});
		}
	}

	return {
		init: function(config) {
			csrf = (config && config.csrf_token) ? config.csrf_token : '';
			if (config && config.has_summary) {
				drawRing();
				wire();
			}
		}
	};
})();
