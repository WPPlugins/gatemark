document.addEventListener('DOMContentLoaded', function () {
	function escapeHtml(str) {
		if (!str) return '';
		return String(str)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	// =========================================================================
	// 1. Tab switching & persistence across refreshes and options saves
	// =========================================================================
	const tabs = document.querySelectorAll('.wp-llm-nav-tab');
	const panels = document.querySelectorAll('.wp-llm-tab-panel');
	const activeTabInput = document.getElementById('wp_llm_active_tab');
	const actionBar = document.getElementById('wp-llm-action-bar');
	const settingsForm = document.getElementById('wp-llm-settings-form');
	const dirtyIndicator = document.getElementById('wp-llm-dirty-indicator');

	if (settingsForm && dirtyIndicator) {
		const markDirty = function (e) {
			if (!e.target || e.target.id === 'wp-llm-bot-filter-input' || e.target.id === 'wp-llm-sim-url' || e.target.id === 'wp-llm-sim-agent' || e.target.id === 'wp-llm-pin-post-select') {
				return;
			}
			if (e.target.name && e.target.name.indexOf('wp_llm_full_control_settings') === 0) {
				dirtyIndicator.style.display = 'inline-flex';
			}
		};
		settingsForm.addEventListener('change', markDirty);
		settingsForm.addEventListener('input', markDirty);
		settingsForm.addEventListener('submit', function () {
			dirtyIndicator.style.display = 'none';
		});
	}

	function updateRefererInputs(tabId) {
		const referers = document.querySelectorAll('input[name="_wp_http_referer"]');
		referers.forEach(function (inp) {
			try {
				const u = new URL(inp.value, window.location.origin);
				u.searchParams.set('tab', tabId);
				inp.value = u.pathname + u.search + u.hash;
			} catch (e) {
				if (inp.value.indexOf('tab=') !== -1) {
					inp.value = inp.value.replace(/tab=[^&]+/, 'tab=' + tabId);
				} else {
					inp.value += (inp.value.indexOf('?') !== -1 ? '&' : '?') + 'tab=' + tabId;
				}
			}
		});
	}

	function activateTab(tabId) {
		const panel = document.getElementById('wp-llm-panel-' + tabId);
		if (!panel) {
			return;
		}

		tabs.forEach(function (t) {
			const active = t.getAttribute('data-tab') === tabId;
			t.classList.toggle('nav-tab-active', active);
			if (active) t.setAttribute('aria-current', 'page');
			else t.removeAttribute('aria-current');
		});
		panels.forEach(function (p) {
			p.classList.toggle('active', p.id === 'wp-llm-panel-' + tabId);
		});

		if (activeTabInput) {
			activeTabInput.value = tabId;
		}
		if (actionBar) {
			actionBar.style.display = tabId === 'coverage' ? 'none' : '';
		}

		try {
			sessionStorage.setItem('wp_llm_active_tab', tabId);
		} catch (e) {
			// Storage full or private browsing
		}

		updateRefererInputs(tabId);

		if (history.replaceState) {
			const url = new URL(window.location.href);
			url.searchParams.set('tab', tabId);
			url.hash = tabId;
			history.replaceState(null, '', url.toString());
		}
	}

	// Restore tab state on page load: check URL param, hash, or sessionStorage
	const urlParams = new URLSearchParams(window.location.search);
	const initialTab = urlParams.get('tab') ||
		(window.location.hash ? window.location.hash.replace(/^#/, '') : '') ||
		(function () {
			try { return sessionStorage.getItem('wp_llm_active_tab'); } catch (e) { return null; }
		})();

	if (initialTab && document.getElementById('wp-llm-panel-' + initialTab)) {
		activateTab(initialTab);
	} else {
		const selected = document.querySelector('.wp-llm-nav-tab.nav-tab-active');
		if (selected) selected.setAttribute('aria-current', 'page');
	}

	tabs.forEach(function (tab) {
		tab.addEventListener('click', function (e) {
			if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || (e.button && e.button !== 0)) {
				return;
			}
			e.preventDefault();
			activateTab(this.getAttribute('data-tab'));
		});
	});

	// Delegate tab switching for in-page guide buttons
	const switchTabBtns = document.querySelectorAll('.wp-llm-switch-tab');
	switchTabBtns.forEach(function (btn) {
		btn.addEventListener('click', function (e) {
			if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || (e.button && e.button !== 0)) {
				return;
			}
			e.preventDefault();
			const targetTab = this.getAttribute('data-tab');
			if (targetTab) {
				activateTab(targetTab);
				const persona = this.getAttribute('data-persona');
				if (persona) {
					const agentSelect = document.getElementById('wp-llm-sim-agent');
					if (agentSelect) {
						agentSelect.value = persona;
					}
				}
				if (targetTab === 'inspector') {
					const simInput = document.getElementById('wp-llm-sim-url');
					if (simInput) {
						simInput.focus();
					}
				}
			}
		});
	});

	// Smooth scroll to presets
	const scrollPresetsBtns = document.querySelectorAll('.wp-llm-scroll-presets');
	scrollPresetsBtns.forEach(function (btn) {
		btn.addEventListener('click', function (e) {
			e.preventDefault();
			const presetsSection = document.getElementById('wp-llm-presets-section');
			if (presetsSection) {
				presetsSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
		});
	});

	// =========================================================================
	// First Delivery Checklist / Get Started Guide (Dismiss & Reopen)
	// =========================================================================
	const guideCard = document.getElementById('wp-llm-get-started-card');
	const reopenWrap = document.getElementById('wp-llm-reopen-guide-wrap');
	const dismissBtn = document.getElementById('wp-llm-dismiss-guide');
	const reopenBtn = document.getElementById('wp-llm-reopen-guide');

	if (guideCard && reopenWrap) {
		try {
			if (localStorage.getItem('wp_llm_get_started_dismissed') === '1') {
				guideCard.style.display = 'none';
				reopenWrap.style.display = 'block';
			}
		} catch (e) {
			// Private browsing or storage restricted
		}

		if (dismissBtn) {
			dismissBtn.addEventListener('click', function (e) {
				e.preventDefault();
				guideCard.style.display = 'none';
				reopenWrap.style.display = 'block';
				try {
					localStorage.setItem('wp_llm_get_started_dismissed', '1');
				} catch (err) {}
			});
		}

		if (reopenBtn) {
			reopenBtn.addEventListener('click', function (e) {
				e.preventDefault();
				guideCard.style.display = 'block';
				reopenWrap.style.display = 'none';
				try {
					localStorage.removeItem('wp_llm_get_started_dismissed');
				} catch (err) {}
			});
		}
	}

	// =========================================================================
	// Preset Review & Confirmation Modal
	// =========================================================================
	const presetModal = document.getElementById('wp-llm-preset-modal');
	const presetTriggers = document.querySelectorAll('.wp-llm-preset-trigger');
	const modalTitle = document.getElementById('wp-llm-modal-title');
	const modalDiffContent = document.getElementById('wp-llm-modal-diff-content');
	const confirmBtn = document.getElementById('wp-llm-confirm-preset');
	const cancelBtn = document.getElementById('wp-llm-cancel-preset');
	const closeBtn = document.querySelector('.wp-llm-modal-close');

	function closeModal() {
		if (presetModal) {
			presetModal.style.display = 'none';
		}
	}

	if (presetModal && presetTriggers.length > 0) {
		presetTriggers.forEach(function (trigger) {
			trigger.addEventListener('click', function (e) {
				e.preventDefault();
				const preset = this.getAttribute('data-preset');
				const title = this.getAttribute('data-title');
				let diff = null;

				try {
					diff = JSON.parse(this.getAttribute('data-diff') || '{}');
				} catch (err) {
					diff = { total_changes: 0, categories: {} };
				}

				if (modalTitle) {
					modalTitle.textContent = 'Review Preset Changes: ' + (title || preset);
				}
				if (confirmBtn) {
					confirmBtn.value = preset;
				}

				if (modalDiffContent) {
					if (!diff || diff.total_changes === 0) {
						modalDiffContent.innerHTML = '<div class="wp-llm-diff-no-changes">No settings will change. Current saved settings already match this preset profile.</div>';
					} else {
						let html = '<div class="wp-llm-diff-summary" style="margin-bottom: 14px; font-weight: 600; color: var(--wp-llm-slate-800);">' +
							diff.total_changes + ' setting(s) will be modified upon confirmation:</div>';

						for (const catKey in diff.categories) {
							if (!Object.prototype.hasOwnProperty.call(diff.categories, catKey)) continue;
							const cat = diff.categories[catKey];
							const hasChanges = (cat.changes && cat.changes.length > 0);
							const hasBotChanges = (cat.bot_changes && cat.bot_changes.total > 0);

							if (!hasChanges && !hasBotChanges) continue;

							html += '<div class="wp-llm-diff-category">';
							html += '<h4 class="wp-llm-diff-category-title">' + escapeHtml(cat.label) + '</h4>';

							if (hasChanges) {
								html += '<table class="wp-llm-diff-table"><tbody>';
								cat.changes.forEach(function (ch) {
									const stateClass = ch.state === 'enabled' ? 'is-enabled' : (ch.state === 'disabled' ? 'is-disabled' : '');
									html += '<tr class="wp-llm-diff-change-row">';
									html += '<td class="wp-llm-diff-label">' + escapeHtml(ch.label) + '</td>';
									html += '<td class="wp-llm-diff-transition">';
									html += '<span class="wp-llm-diff-val-before">' + escapeHtml(ch.before) + '</span> → ';
									html += '<span class="wp-llm-diff-val-after ' + stateClass + '">' + escapeHtml(ch.after) + '</span>';
									html += '</td></tr>';
								});
								html += '</tbody></table>';
							}

							if (hasBotChanges) {
								const bc = cat.bot_changes;
								html += '<div class="wp-llm-bot-diff-box">';
								html += '<div class="wp-llm-bot-diff-summary"><strong>Crawler rules for ' + bc.total + ' AI bots will change:</strong></div>';

								if (bc.to_disallow && bc.to_disallow.length > 0) {
									html += '<div style="margin-bottom: 4px; color: var(--wp-llm-danger); font-size: 12.5px;">• Set to Disallow (' + bc.to_disallow.length + '): ' + escapeHtml(bc.to_disallow.join(', ')) + '</div>';
								}
								if (bc.to_allow && bc.to_allow.length > 0) {
									html += '<div style="margin-bottom: 4px; color: var(--wp-llm-success); font-size: 12.5px;">• Set to Allow (' + bc.to_allow.length + '): ' + escapeHtml(bc.to_allow.join(', ')) + '</div>';
								}

								if (bc.details && bc.details.length > 0) {
									html += '<details class="wp-llm-bot-diff-details">';
									html += '<summary>View detailed per-bot transitions (' + bc.details.length + ' bots)</summary>';
									html += '<ul class="wp-llm-bot-diff-list">';
									bc.details.forEach(function (d) {
										html += '<li><code>' + escapeHtml(d.bot) + '</code> (' + escapeHtml(d.vendor || 'AI Crawler') + '): <em>' + escapeHtml(d.before) + '</em> → <strong>' + escapeHtml(d.after) + '</strong></li>';
									});
									html += '</ul></details>';
								}
								html += '</div>';
							}

							html += '</div>';
						}

						modalDiffContent.innerHTML = html;
					}
				}

				presetModal.style.display = 'flex';
			});
		});

		if (cancelBtn) {
			cancelBtn.addEventListener('click', function (e) {
				e.preventDefault();
				closeModal();
			});
		}

		if (closeBtn) {
			closeBtn.addEventListener('click', function (e) {
				e.preventDefault();
				closeModal();
			});
		}

		presetModal.addEventListener('click', function (e) {
			if (e.target === presetModal) {
				closeModal();
			}
		});

		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && presetModal.style.display === 'flex') {
				closeModal();
			}
		});
	}

	// =========================================================================
	// 2. Real-Time Bot Filter in Tab 5 (robots.txt & AI Bots)
	// =========================================================================
	const botFilterInput = document.getElementById('wp-llm-bot-filter-input');
	const botTable = document.getElementById('wp-llm-robots-bot-table') || document.querySelector('#wp-llm-panel-robots .wp-llm-bot-table');

	if (botFilterInput && botTable) {
		const botRows = botTable.querySelectorAll('tbody tr');
		let noBotsRow = document.getElementById('wp-llm-no-bots-row');

		if (!noBotsRow) {
			noBotsRow = document.createElement('tr');
			noBotsRow.id = 'wp-llm-no-bots-row';
			noBotsRow.style.display = 'none';
			noBotsRow.innerHTML = '<td colspan="4" style="text-align: center; padding: 24px; color: #646970; font-style: italic;">No AI bots match your filter.</td>';
			const tbody = botTable.querySelector('tbody');
			if (tbody) {
				tbody.appendChild(noBotsRow);
			}
		}

		botFilterInput.addEventListener('input', function () {
			const query = this.value.trim().toLowerCase();
			let visibleCount = 0;

			botRows.forEach(function (row) {
				if (row.id === 'wp-llm-no-bots-row') {
					return;
				}
				const rowText = row.textContent.toLowerCase();
				if (!query || rowText.indexOf(query) !== -1) {
					row.style.display = '';
					visibleCount++;
				} else {
					row.style.display = 'none';
				}
			});

			if (noBotsRow) {
				noBotsRow.style.display = visibleCount === 0 ? '' : 'none';
			}
		});
	}

	// =========================================================================
	// 3. Toggle custom bot path textarea visibility when mode === 'custom'
	// =========================================================================
	const botSelects = document.querySelectorAll('.wp-llm-bot-rule-select');
	botSelects.forEach(function (select) {
		select.addEventListener('change', function () {
			const botKey = this.getAttribute('data-bot');
			const customWrap = document.getElementById('wp-llm-custom-path-' + botKey);
			if (customWrap) {
				customWrap.style.display = this.value === 'custom' ? 'block' : 'none';
			}
		});
	});

	// Bulk bot rule buttons
	const bulkButtons = document.querySelectorAll('.wp-llm-bulk-bot-btn');
	bulkButtons.forEach(function (btn) {
		btn.addEventListener('click', function (e) {
			e.preventDefault();
			const category = this.getAttribute('data-category');
			const action = this.getAttribute('data-action');
			botSelects.forEach(function (select) {
				if (category === 'all' || select.getAttribute('data-category') === category) {
					select.value = action;
					select.dispatchEvent(new Event('change'));
				}
			});
		});
	});

	// =========================================================================
	// 4. One-Click Copy Tooling for Code Previews
	// =========================================================================
	function setupCopyButtons() {
		const codeBlocks = document.querySelectorAll('.wp-llm-code-preview');
		codeBlocks.forEach(function (block) {
			if (block.closest('.wp-llm-code-wrapper')) {
				return;
			}
			const wrapper = document.createElement('div');
			wrapper.className = 'wp-llm-code-wrapper';
			block.parentNode.insertBefore(wrapper, block);
			wrapper.appendChild(block);

			const copyBtn = document.createElement('button');
			copyBtn.type = 'button';
			copyBtn.className = 'wp-llm-copy-btn';
			copyBtn.textContent = 'Copy';
			wrapper.appendChild(copyBtn);

			copyBtn.addEventListener('click', function () {
				const textToCopy = block.textContent;
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(textToCopy).then(function () {
						copyBtn.textContent = 'Copied!';
						copyBtn.classList.add('copied');
						setTimeout(function () {
							copyBtn.textContent = 'Copy';
							copyBtn.classList.remove('copied');
						}, 2000);
					});
				} else {
					const ta = document.createElement('textarea');
					ta.value = textToCopy;
					document.body.appendChild(ta);
					ta.select();
					document.execCommand('copy');
					document.body.removeChild(ta);
					copyBtn.textContent = 'Copied!';
					copyBtn.classList.add('copied');
					setTimeout(function () {
						copyBtn.textContent = 'Copy';
						copyBtn.classList.remove('copied');
					}, 2000);
				}
			});
		});
	}
	setupCopyButtons();

	// =========================================================================
	// 5. Interactive AI Simulator in Tab 6
	// =========================================================================
	const simBtn = document.getElementById('wp-llm-run-sim-btn');
	const simOutput = document.getElementById('wp-llm-sim-output');
	const simUrlInput = document.getElementById('wp-llm-sim-url');
	const simAgentSelect = document.getElementById('wp-llm-sim-agent');

	if (simBtn && simOutput && simUrlInput && simAgentSelect) {
		simBtn.addEventListener('click', function (e) {
			e.preventDefault();
			const targetUrl = simUrlInput.value.trim();
			if (!targetUrl) {
				alert('Please enter or select a URL to test.');
				return;
			}

			const mode = simAgentSelect.value;
			simOutput.style.display = 'block';
			simOutput.textContent = 'Simulating ' + mode + ' request to ' + targetUrl + '…';

			if (typeof wpLlmAdmin !== 'undefined' && wpLlmAdmin.ajaxUrl && wpLlmAdmin.nonce) {
				const formData = new URLSearchParams();
				formData.append('action', 'wp_llm_simulate_request');
				formData.append('nonce', wpLlmAdmin.nonce);
				formData.append('url', targetUrl);
				formData.append('persona', mode);

				fetch(wpLlmAdmin.ajaxUrl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: formData.toString()
				})
					.then(function (res) { return res.json(); })
					.then(function (json) {
						if (!json || !json.success || !json.data) {
							const msg = (json && json.data && json.data.message) ? json.data.message : 'Unknown error';
							simOutput.textContent = 'Simulation error: ' + msg;
							return;
						}
						const d = json.data;
						renderSimulatorResult(d);
					})
					.catch(function (err) {
						simOutput.textContent = 'Simulation error: ' + err.message;
					});
				return;
			}

			// Fallback direct browser fetch if ajax config is missing
			const reqHeaders = {};
			if (mode === 'claude_code') {
				reqHeaders['Accept'] = 'text/markdown';
			} else if (mode === 'browser') {
				reqHeaders['Accept'] = 'text/html,application/xhtml+xml';
			}

			const startTime = performance.now();
			fetch(targetUrl, { headers: reqHeaders })
				.then(function (res) {
					const latency = Math.round(performance.now() - startTime);
					const outHeaders = {};
					res.headers.forEach(function (val, key) {
						if (key.startsWith('x-') || key === 'content-type' || key === 'vary' || key === 'link') {
							outHeaders[key] = val;
						}
					});
					return res.text().then(function (body) {
						renderSimulatorResult({
							status: res.status,
							status_text: res.statusText,
							latency_ms: latency,
							headers: outHeaders,
							body: body.substring(0, 800) + (body.length > 800 ? '\n... [truncated]' : '')
						});
					});
				})
				.catch(function (err) {
					simOutput.textContent = 'Simulation error: ' + err.message;
				});
		});

		function renderSimulatorResult(d) {
			const status = d.status || 200;
			let statusClass = 'wp-llm-status-2xx';
			if (status >= 300 && status < 400) {
				statusClass = 'wp-llm-status-3xx';
			} else if (status >= 400 && status < 500) {
				statusClass = 'wp-llm-status-4xx';
			} else if (status >= 500) {
				statusClass = 'wp-llm-status-5xx';
			}

			let html = '<div class="wp-llm-sim-status-row">';
			html += '<div>';
			html += '<span class="wp-llm-status-tag ' + statusClass + '">HTTP ' + status + ' ' + escapeHtml(d.status_text || '') + '</span>';
			if (d.latency_ms !== undefined) {
				html += ' <span class="wp-llm-latency-pill">⏱️ ' + d.latency_ms + ' ms</span>';
			}
			html += '</div>';
			html += '<button type="button" class="button button-small" id="wp-llm-sim-copy-btn">Copy Output</button>';
			html += '</div>';

			let textToCopy = 'HTTP/1.1 ' + status + ' ' + (d.status_text || '') + '\n';
			if (d.latency_ms) {
				textToCopy += 'Latency: ' + d.latency_ms + ' ms\n';
			}

			if (d.headers && Object.keys(d.headers).length > 0) {
				html += '<div style="color: #72aee6; font-weight: 600; margin-bottom: 4px;">Response Headers:</div>';
				html += '<div style="color: #d4d4d4; margin-bottom: 12px; font-size: 12px;">';
				Object.keys(d.headers).forEach(function (k) {
					html += '<span style="color: #79c0ff;">' + escapeHtml(k) + ':</span> ' + escapeHtml(d.headers[k]) + '<br>';
					textToCopy += k + ': ' + d.headers[k] + '\n';
				});
				html += '</div>';
			}

			textToCopy += '\n--- Response Body Preview ---\n' + (d.body || '');

			html += '<div style="color: #72aee6; font-weight: 600; margin-bottom: 4px;">Response Body Preview:</div>';
			html += '<div style="background: rgba(0,0,0,0.3); padding: 10px; border-radius: 4px; overflow-x: auto; color: #e6edf3; font-size: 12px; white-space: pre-wrap;">' + escapeHtml(d.body || '') + '</div>';

			simOutput.innerHTML = html;

			const copyBtn = document.getElementById('wp-llm-sim-copy-btn');
			if (copyBtn) {
				copyBtn.addEventListener('click', function () {
					if (navigator.clipboard && navigator.clipboard.writeText) {
						navigator.clipboard.writeText(textToCopy).then(function () {
							copyBtn.textContent = 'Copied!';
							setTimeout(function () { copyBtn.textContent = 'Copy Output'; }, 2000);
						});
					} else {
						const ta = document.createElement('textarea');
						ta.value = textToCopy;
						document.body.appendChild(ta);
						ta.select();
						document.execCommand('copy');
						document.body.removeChild(ta);
						copyBtn.textContent = 'Copied!';
						setTimeout(function () { copyBtn.textContent = 'Copy Output'; }, 2000);
					}
				});
			}
		}
	}

	// =========================================================================
	// 6. Pinned Key Pages reordering and removal
	// =========================================================================
	const pinnedList = document.getElementById('wp-llm-pinned-posts-list');
	const addPinBtn = document.getElementById('wp-llm-add-pin-btn');
	const pinSelect = document.getElementById('wp-llm-pin-post-select');

	if (pinnedList && addPinBtn && pinSelect) {
		function attachItemHandlers(li) {
			const upBtn = li.querySelector('.wp-llm-pin-up-btn');
			const downBtn = li.querySelector('.wp-llm-pin-down-btn');
			const removeBtn = li.querySelector('.wp-llm-pin-remove-btn');

			if (upBtn) {
				upBtn.onclick = function () {
					const prev = li.previousElementSibling;
					if (prev) {
						pinnedList.insertBefore(li, prev);
					}
				};
			}
			if (downBtn) {
				downBtn.onclick = function () {
					const next = li.nextElementSibling;
					if (next) {
						pinnedList.insertBefore(next, li);
					}
				};
			}
			if (removeBtn) {
				removeBtn.onclick = function () {
					li.remove();
				};
			}
		}

		pinnedList.querySelectorAll('.wp-llm-pinned-item').forEach(attachItemHandlers);

		addPinBtn.addEventListener('click', function () {
			const val = pinSelect.value;
			if (!val) return;

			// Check if already in list
			const existing = pinnedList.querySelector('input[value="' + val + '"]');
			if (existing) {
				alert('This item is already pinned.');
				return;
			}

			const selectedOpt = pinSelect.options[pinSelect.selectedIndex];
			const text = selectedOpt.text;
			const isEligible = selectedOpt.getAttribute('data-eligible') === '1';
			const reason = selectedOpt.getAttribute('data-reason') || '';

			const li = document.createElement('li');
			li.className = 'wp-llm-pinned-item';
			li.style.cssText = 'display: flex; align-items: center; gap: 8px; margin-bottom: 8px; padding: 8px 12px; background: #fff; border: 1px solid #c3c4c7; border-radius: 4px;';

			const badgeHtml = isEligible
				? '<span class="wp-llm-badge wp-llm-badge-eligible" style="background:#edf8ee;color:#1e7e34;padding:2px 8px;border-radius:3px;font-size:11px;font-weight:600;border:1px solid #c3e6cb;">Eligible</span>'
				: '<span class="wp-llm-badge wp-llm-badge-ineligible" style="background:#fcf0f2;color:#d63638;padding:2px 8px;border-radius:3px;font-size:11px;font-weight:600;border:1px solid #f8c9cf;">Ineligible: ' + escapeHtml(reason) + '</span>';

			li.innerHTML = '<button type="button" class="button button-small wp-llm-pin-up-btn" title="Move Up">▲</button>' +
				'<button type="button" class="button button-small wp-llm-pin-down-btn" title="Move Down">▼</button>' +
				'<span style="flex: 1; font-weight: 500;">' + escapeHtml(text) + '</span>' +
				badgeHtml +
				'<input type="hidden" name="wp_llm_full_control_settings[llms_txt_pinned_post_ids][]" value="' + escapeHtml(val) + '" />' +
				'<button type="button" class="button button-small button-link-delete wp-llm-pin-remove-btn" title="Remove Pin">✕</button>';

			pinnedList.appendChild(li);
			attachItemHandlers(li);
			pinSelect.value = '';
		});
	}

	// =========================================================================
	// 7. Telemetry Traffic Filtering
	// =========================================================================
	const filterTrafficBtn = document.getElementById('wp-llm-filter-traffic-btn');
	const telemetryRangeSelect = document.getElementById('wp-llm-telemetry-range');
	const telemetryTypeSelect = document.getElementById('wp-llm-telemetry-type');

	if (filterTrafficBtn && telemetryRangeSelect && telemetryTypeSelect) {
		filterTrafficBtn.addEventListener('click', function () {
			const range = telemetryRangeSelect.value;
			const type = telemetryTypeSelect.value;
			const url = new URL(window.location.href);
			url.searchParams.set('tab', 'inspector');
			url.searchParams.set('telemetry_range', range);
			if (type) {
				url.searchParams.set('telemetry_type', type);
			} else {
				url.searchParams.delete('telemetry_type');
			}
			url.hash = 'inspector';
			window.location.href = url.toString();
		});
	}
});
