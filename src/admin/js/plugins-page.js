/**
 * "Check for Updates" link on the WordPress plugins page
 *
 * Reads everything from the clicked link, and marks the event as handled, so
 * several plugins can load their own copy of this script.
 */

(() => {
	document.addEventListener('click', (event) => {
		if (event.__wpGhUpdaterHandled === true || !(event.target instanceof Element)) {
			return;
		}

		const link = event.target.closest('[data-wp-gh-release-updater-check]');

		if (!link) {
			return;
		}

		event.__wpGhUpdaterHandled = true;
		event.preventDefault();
		checkForUpdates(link);
	});

	function checkForUpdates(link) {
		const { action, ajaxUrl, plugin, nonce } = link.dataset;
		const originalText = link.textContent;

		if (!action || !ajaxUrl || !plugin || !nonce) {
			console.error('Updater link is missing required data attributes');
			return;
		}

		function showResult(text, color, resetDelay) {
			link.textContent = text;
			link.style.color = color;

			if (resetDelay) {
				setTimeout(() => {
					link.textContent = originalText;
					link.style.color = '';
					link.style.opacity = '';
					link.style.pointerEvents = '';
				}, resetDelay);
			}
		}

		link.textContent = 'Checking...';
		link.style.opacity = '0.6';
		link.style.pointerEvents = 'none';

		const body = new FormData();
		body.append('action', action);
		body.append('plugin', plugin);
		body.append('nonce', nonce);

		fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body })
			.then((response) => {
				if (!response.ok) {
					throw new Error('Network response was not ok');
				}
				if (!response.headers.get('content-type')?.includes('application/json')) {
					throw new Error('Server returned non-JSON response');
				}
				return response.json();
			})
			.then(({ success, data }) => {
				if (!success) {
					showResult('Check Failed', '#dc3232', 5000);
				} else if (data.update_available) {
					// Reload to show WordPress' own update button.
					showResult(`✓ ${data.message}`, '#46b450');
					setTimeout(() => window.location.reload(), 1000);
				} else {
					showResult(`✓ ${data.message}`, '#46b450', 3000);
				}
			})
			.catch((error) => {
				console.error('AJAX error:', error);
				showResult('Check Failed', '#dc3232', 5000);
			});
	}
})();
