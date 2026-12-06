/**
 * Geo Regional Router - Frontend Switcher Modal & Optional Geo-Prompt Controller
 */
(function () {
	'use strict';

	if (typeof window === 'undefined') {
		return;
	}

	function escapeHtml(text) {
		if (text === null || text === undefined) {
			return '';
		}
		return String(text)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	function isSafeSameHostUrl(rawUrl) {
		if (!rawUrl || typeof rawUrl !== 'string') {
			return false;
		}
		try {
			const parsed = new URL(rawUrl, window.location.origin);
			if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
				return false;
			}
			return parsed.hostname === window.location.hostname;
		} catch (e) {
			return false;
		}
	}

	function getCookie(name) {
		const match = document.cookie.match(new RegExp('(^|;\\s*)(' + name + ')=([^;]*)'));
		return match ? decodeURIComponent(match[3]) : null;
	}

	function setCookie(name, value, days) {
		let expires = '';
		if (days && days > 0) {
			const date = new Date();
			date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
			expires = '; expires=' + date.toUTCString();
		}
		const isSecure = window.location.protocol === 'https:' ? '; Secure' : '';
		document.cookie = name + '=' + encodeURIComponent(value) + expires + '; path=/; SameSite=Lax' + isSecure;
	}

	/**
	 * Refresh nonces inside rendered switcher links/forms when a page has been served from full-page cache.
	 */
	function refreshSwitcherNonces(freshNonce) {
		if (!freshNonce) {
			return;
		}
		if (window.grrPromptConfig) {
			window.grrPromptConfig.switchNonce = freshNonce;
		}
		const links = document.querySelectorAll('.grr-region-card[href], .grr-switcher-btn[href], .grr-clear-preference-link[href]');
		links.forEach(function (link) {
			try {
				const url = new URL(link.getAttribute('href'), window.location.origin);
				if (url.searchParams.has('_wpnonce')) {
					url.searchParams.set('_wpnonce', freshNonce);
					link.setAttribute('href', url.toString());
				}
			} catch (e) {}
		});

		const hiddenInputs = document.querySelectorAll('.grr-frontend-switcher input[name="_wpnonce"]');
		hiddenInputs.forEach(function (input) {
			input.value = freshNonce;
		});
	}

	function fetchFreshSwitchNonce() {
		if (!window.grrPromptConfig || !window.grrPromptConfig.restUrl) {
			return Promise.resolve(window.grrPromptConfig ? window.grrPromptConfig.switchNonce : '');
		}
		return fetch(window.grrPromptConfig.restUrl, {
			method: 'GET',
			headers: { 'Accept': 'application/json' },
			cache: 'no-store'
		})
		.then(function (r) { return r.ok ? r.json() : null; })
		.then(function (data) {
			if (data && data.switch_nonce) {
				refreshSwitcherNonces(data.switch_nonce);
				return data.switch_nonce;
			}
			return window.grrPromptConfig.switchNonce || '';
		})
		.catch(function () {
			return window.grrPromptConfig ? (window.grrPromptConfig.switchNonce || '') : '';
		});
	}

	function getFocusableElements(container) {
		return Array.prototype.slice.call(
			container.querySelectorAll('a[href], button:not([disabled]), select:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])')
		).filter(function (el) {
			return el.offsetParent !== null;
		});
	}

	function trapFocusInContainer(e, container) {
		if (e.key !== 'Tab') {
			return;
		}
		const focusable = getFocusableElements(container);
		if (!focusable.length) {
			return;
		}
		const first = focusable[0];
		const last = focusable[focusable.length - 1];
		if (e.shiftKey && document.activeElement === first) {
			e.preventDefault();
			last.focus();
		} else if (!e.shiftKey && document.activeElement === last) {
			e.preventDefault();
			first.focus();
		}
	}

	/**
	 * Setup inline switcher forms/buttons so cached pages refresh nonces before switching.
	 */
	function initInlineSwitchers() {
		const hasInline = document.querySelector('.grr-frontend-switcher, .grr-switcher-buttons');
		if (hasInline) {
			fetchFreshSwitchNonce();
		}

		document.addEventListener('change', function (e) {
			const select = e.target.closest('.grr-frontend-switcher .grr-switcher-select');
			if (!select || !select.form) {
				return;
			}
			e.preventDefault();
			const market = select.value;
			if (!market) {
				return;
			}
			fetchFreshSwitchNonce().then(function (nonce) {
				const nonceInput = select.form.querySelector('input[name="_wpnonce"]');
				if (nonceInput && nonce) {
					nonceInput.value = nonce;
				}
				select.form.submit();
			});
		});

		document.addEventListener('click', function (e) {
			const link = e.target.closest('.grr-switcher-btn[data-grr-market], .grr-region-card[data-grr-market], .grr-clear-preference-link[data-grr-clear]');
			if (!link || !window.grrPromptConfig || !window.grrPromptConfig.ajaxUrl) {
				return;
			}
			e.preventDefault();
			const isClear = link.hasAttribute('data-grr-clear');
			const market = link.getAttribute('data-grr-market') || '';

			fetchFreshSwitchNonce().then(function (nonce) {
				const body = new URLSearchParams();
				body.set('action', 'grr_switch_market');
				body.set('nonce', nonce || window.grrPromptConfig.switchNonce || '');
				body.set('switch_action', isClear ? 'clear_market' : 'switch_market');
				if (!isClear && market) {
					body.set('market', market);
				}

				return fetch(window.grrPromptConfig.ajaxUrl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
					body: body.toString()
				}).then(function (res) { return res.json(); });
			})
			.then(function (res) {
				if (res && res.success && res.data && res.data.redirect_url && isSafeSameHostUrl(res.data.redirect_url)) {
					window.location.href = res.data.redirect_url;
				} else if (link.getAttribute('href')) {
					window.location.href = link.getAttribute('href');
				}
			})
			.catch(function () {
				if (link.getAttribute('href')) {
					window.location.href = link.getAttribute('href');
				}
			});
		});
	}

	/**
	 * Setup Full-Screen Region Selector Modal handlers with keyboard focus trapping.
	 */
	function initRegionModal() {
		const modal = document.getElementById('grrRegionModal');
		if (!modal) {
			return;
		}

		const backdrop = document.getElementById('grrRegionModalBackdrop');
		const closeBtn = document.getElementById('grrCloseRegionModal');
		const searchInput = document.getElementById('grrRegionSearch');
		const emptyNotice = document.getElementById('grrRegionEmpty');
		let nonceRefreshed = false;
		let lastTrigger = null;

		function filterRegionCards(query) {
			const q = (query || '').trim().toLowerCase();
			const cards = modal.querySelectorAll('.grr-region-card');
			let visibleCount = 0;

			cards.forEach(function (card) {
				const haystack = (card.getAttribute('data-grr-search') || card.textContent || '').toLowerCase();
				const match = !q || haystack.indexOf(q) !== -1;
				card.hidden = !match;
				if (match) {
					visibleCount++;
				}
			});

			if (emptyNotice) {
				emptyNotice.hidden = visibleCount > 0;
			}
		}

		if (searchInput) {
			searchInput.addEventListener('input', function () {
				filterRegionCards(searchInput.value);
			});
		}

		function setTriggersExpanded(expanded) {
			const triggers = document.querySelectorAll('#grrOpenRegionModal, .grr-footer-trigger, .grr-header-cart-trigger, .grr-region-trigger');
			triggers.forEach(function (t) {
				if (t.hasAttribute('aria-expanded')) {
					t.setAttribute('aria-expanded', expanded ? 'true' : 'false');
				}
			});
		}

		function openModal(triggerEl) {
			lastTrigger = triggerEl || document.activeElement;
			if (searchInput) {
				searchInput.value = '';
				filterRegionCards('');
			}
			modal.classList.add('is-active');
			modal.setAttribute('aria-hidden', 'false');
			setTriggersExpanded(true);
			document.body.style.overflow = 'hidden';

			if (searchInput) {
				searchInput.focus();
			} else if (closeBtn) {
				closeBtn.focus();
			} else {
				const focusable = getFocusableElements(modal);
				if (focusable.length) {
					focusable[0].focus();
				}
			}

			if (!nonceRefreshed) {
				nonceRefreshed = true;
				fetchFreshSwitchNonce();
			}
		}

		function closeModal() {
			modal.classList.remove('is-active');
			modal.setAttribute('aria-hidden', 'true');
			setTriggersExpanded(false);
			document.body.style.overflow = '';

			if (lastTrigger && typeof lastTrigger.focus === 'function') {
				lastTrigger.focus();
			}
			lastTrigger = null;
		}

		document.addEventListener('click', function (e) {
			const trigger = e.target.closest('#grrOpenRegionModal, .grr-footer-trigger, .grr-header-cart-trigger, .grr-region-trigger, a[href="#region-modal"], a[href$="#region-modal"]');
			if (trigger) {
				e.preventDefault();
				openModal(trigger);
			}
		});

		if (backdrop) {
			backdrop.addEventListener('click', closeModal);
		}

		if (closeBtn) {
			closeBtn.addEventListener('click', closeModal);
		}

		document.addEventListener('keydown', function (e) {
			if (!modal.classList.contains('is-active')) {
				return;
			}
			if (e.key === 'Escape' || e.keyCode === 27) {
				closeModal();
			} else if (e.key === 'Tab') {
				trapFocusInContainer(e, modal);
			}
		});
	}

	/**
	 * Optional Client-Side Geo-Prompt (only active when Routing Mode is explicitly set to 'prompt').
	 */
	function runGeoPrompt() {
		if (typeof window.grrPromptConfig === 'undefined' || !window.grrPromptConfig.promptEnabled) {
			return;
		}

		if (window.location.search.indexOf('skipredirect') !== -1 || window.location.search.indexOf('preview=true') !== -1) {
			return;
		}

		if (getCookie('grr_choice_dismissed') === '1') {
			return;
		}

		try {
			if (sessionStorage.getItem('grr_session_shown') === '1') {
				return;
			}
		} catch (e) {}

		if (getCookie('grr_session_shown') === '1') {
			return;
		}

		const delay = Math.max(0, parseInt(window.grrPromptConfig.delay, 10) || 1500);
		setTimeout(fetchGeoData, delay);
	}

	function fetchGeoData() {
		const currentUrl = window.location.href;
		const endpoint = window.grrPromptConfig.restUrl + (window.grrPromptConfig.restUrl.indexOf('?') === -1 ? '?' : '&') +
			'current_url=' + encodeURIComponent(currentUrl);

		fetch(endpoint, {
			method: 'GET',
			headers: { 'Accept': 'application/json' },
			cache: 'no-store'
		})
		.then(function (response) {
			if (!response.ok) {
				throw new Error('Network response was not ok (' + response.status + ')');
			}
			return response.json();
		})
		.then(function (data) {
			if (data && data.switch_nonce) {
				refreshSwitcherNonces(data.switch_nonce);
			}
			if (!data || !data.success || !data.should_switch || !data.switch_url) {
				return;
			}
			if (!isSafeSameHostUrl(data.switch_url)) {
				return;
			}
			renderPrompt(data);
		})
		.catch(function () {});
	}

	function renderPrompt(data) {
		const style = window.grrPromptConfig.style || 'card';
		const i18n = window.grrPromptConfig.i18n || {};

		let backdrop = null;
		if (style === 'modal') {
			backdrop = document.createElement('div');
			backdrop.className = 'grr-modal-backdrop';
			document.body.appendChild(backdrop);
		}

		const wrapper = document.createElement('div');
		wrapper.className = 'grr-prompt-wrapper grr-style-' + escapeHtml(style);
		wrapper.setAttribute('role', 'dialog');
		wrapper.setAttribute('aria-modal', 'true');
		wrapper.setAttribute('aria-label', 'Regional Website Selection');

		const safeTargetLabel = escapeHtml(data.target_label || data.country_name || '');
		const safeFlag = escapeHtml(data.flag || '🌐');
		const safeSwitchUrl = escapeHtml(data.switch_url);
		const isSavedPref = data.decision_source === 'preferred_market' || data.country === 'UNKNOWN';

		let visitingFrom;
		let message;
		if (isSavedPref) {
			visitingFrom = escapeHtml(i18n.savedPrefTitle || 'Saved Store Preference');
			message = escapeHtml(i18n.savedPrefMsg || 'Your saved regional store preference is %s. Would you like to continue to your preferred storefront?')
				.replace('%s', safeTargetLabel);
		} else {
			const safeCountryName = escapeHtml(data.country_name || data.country || '');
			visitingFrom = escapeHtml(i18n.visitingFrom || 'Visiting from %s?').replace('%s', safeCountryName);
			message = escapeHtml(i18n.message || 'We noticed you are visiting from %1$s. Would you like to switch to our %2$s site?')
				.replace('%1$s', safeCountryName)
				.replace('%2$s', safeTargetLabel);
		}
		const switchText = escapeHtml(i18n.switchBtn || 'Switch to %s').replace('%s', safeTargetLabel);
		const stayText = escapeHtml(i18n.stayBtn || 'Stay on this site');

		let countdownHtml = '';
		const countdownSeconds = parseInt(window.grrPromptConfig.countdown, 10) || 0;
		if (countdownSeconds > 0) {
			countdownHtml = `
				<div class="grr-countdown-bar-wrap">
					<div class="grr-countdown-bar" id="grrCountdownBar" style="width: 100%;"></div>
				</div>
				<div class="grr-countdown-text">
					<span id="grrCountdownLabel">${escapeHtml(i18n.redirecting || 'Redirecting in %d seconds…').replace('%d', String(countdownSeconds))}</span>
					<button type="button" class="grr-countdown-cancel" id="grrCountdownCancel">${escapeHtml(i18n.cancel || 'Cancel')}</button>
				</div>
			`;
		}

		wrapper.innerHTML = `
			<div class="grr-prompt-inner">
				<div class="grr-prompt-header">
					<div class="grr-prompt-badge">
						<span class="grr-prompt-flag">${safeFlag}</span>
						<span>${visitingFrom}</span>
					</div>
					<button type="button" class="grr-prompt-close" id="grrPromptClose" aria-label="Close">✕</button>
				</div>
				<div class="grr-prompt-body">
					${message}
					${countdownHtml}
				</div>
				<div class="grr-prompt-actions">
					<a href="${safeSwitchUrl}" class="grr-btn-switch" id="grrBtnSwitch">
						<span>${switchText}</span> <span class="grr-btn-arrow" aria-hidden="true">→</span>
					</a>
					<button type="button" class="grr-btn-stay" id="grrBtnStay">
						${stayText}
					</button>
				</div>
			</div>
		`;

		document.body.appendChild(wrapper);

		try {
			sessionStorage.setItem('grr_session_shown', '1');
		} catch (e) {}
		setCookie('grr_session_shown', '1', 0);

		const parsedDismiss = parseInt(window.grrPromptConfig.dismissDays, 10);
		const dismissDays = isNaN(parsedDismiss) ? 7 : Math.max(0, parsedDismiss);
		const previousFocus = document.activeElement;

		function dismissPrompt() {
			try {
				sessionStorage.setItem('grr_session_shown', '1');
			} catch (e) {}
			setCookie('grr_session_shown', '1', 0);
			setCookie('grr_choice_dismissed', '1', dismissDays);

			wrapper.classList.add('grr-fade-out');
			if (backdrop) {
				backdrop.classList.add('grr-fade-out');
			}

			setTimeout(function () {
				if (wrapper.parentNode) {
					wrapper.parentNode.removeChild(wrapper);
				}
				if (backdrop && backdrop.parentNode) {
					backdrop.parentNode.removeChild(backdrop);
				}
				if (previousFocus && typeof previousFocus.focus === 'function') {
					previousFocus.focus();
				}
			}, 420);
		}

		if (countdownSeconds > 0) {
			let remaining = countdownSeconds;
			const bar = wrapper.querySelector('#grrCountdownBar');
			const label = wrapper.querySelector('#grrCountdownLabel');
			const cancelBtn = wrapper.querySelector('#grrCountdownCancel');

			if (bar) {
				bar.style.transition = 'width ' + countdownSeconds + 's linear';
				setTimeout(function () {
					bar.style.width = '0%';
				}, 50);
			}

			const interval = setInterval(function () {
				remaining -= 1;
				if (label) {
					label.textContent = (i18n.redirecting || 'Redirecting in %d seconds…').replace('%d', String(remaining));
				}

				if (remaining <= 0) {
					clearInterval(interval);
					if (isSafeSameHostUrl(data.switch_url)) {
						window.location.href = data.switch_url;
					}
				}
			}, 1000);

			if (cancelBtn) {
				cancelBtn.addEventListener('click', function () {
					clearInterval(interval);
					dismissPrompt();
				});
			}
		} else {
			const rawAutoHide = parseInt(window.grrPromptConfig.autoHide, 10);
			const autoHideMs = rawAutoHide > 100 ? rawAutoHide : (rawAutoHide > 0 ? rawAutoHide * 1000 : 7000);
			setTimeout(dismissPrompt, autoHideMs);
		}

		const stayBtn = wrapper.querySelector('#grrBtnStay');
		if (stayBtn) {
			stayBtn.addEventListener('click', dismissPrompt);
		}

		const closeBtn = wrapper.querySelector('#grrPromptClose');
		if (closeBtn) {
			closeBtn.addEventListener('click', dismissPrompt);
		}

		document.addEventListener('keydown', function escHandler(e) {
			if (!wrapper.parentNode) {
				document.removeEventListener('keydown', escHandler);
				return;
			}
			if (e.key === 'Escape' || e.keyCode === 27) {
				dismissPrompt();
				document.removeEventListener('keydown', escHandler);
			} else if (style === 'modal' && e.key === 'Tab') {
				trapFocusInContainer(e, wrapper);
			}
		});

		if (style === 'modal') {
			const switchEl = wrapper.querySelector('#grrBtnSwitch');
			if (switchEl) {
				switchEl.focus();
			}
		}
	}

	function init() {
		initInlineSwitchers();
		initRegionModal();
		runGeoPrompt();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
