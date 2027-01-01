/**
 * Settings page behavior for WP GitHub Release Updater
 */

document.addEventListener('DOMContentLoaded', () => {
	// The variable name is per plugin, but only this plugin's is on its settings page.
	const configName = Object.keys(window).find(
		(key) => key.endsWith('_GitHubUpdater') && typeof window[key] === 'object'
	);
	const config = window[configName];

	if (!config) {
		return;
	}

	const form = document.getElementById('wp-github-updater-settings-form');
	const testButton = document.getElementById('test-repository');
	const messages = document.getElementById('wp-github-updater-messages');
	const repositoryField = document.getElementById('repository_url');
	const tokenField = document.getElementById('access_token');
	const tokenPlaceholder = tokenField.placeholder;

	function showMessage(message, type) {
		const notice = document.createElement('div');
		notice.className = `notice notice-${type} is-dismissible`;
		notice.innerHTML = `<p>${message}</p>`;

		messages.replaceChildren(notice);
		setTimeout(() => notice.remove(), 5000);
	}

	function setLoading(loading) {
		testButton.classList.toggle('loading', loading);
		testButton.disabled = loading;
	}

	testButton.addEventListener('click', () => {
		setLoading(true);

		fetch(config.ajaxUrl, {
			method: 'POST',
			body: new URLSearchParams({
				action: config.actions.testRepo,
				nonce: config.nonce,
				repository_url: repositoryField.value,
				access_token: tokenField.value,
			}),
		})
			.then((response) => response.json())
			.catch(() => ({ success: false, message: config.strings.error }))
			.then((result) => {
				setLoading(false);
				showMessage(result.message, result.success ? 'success' : 'error');
			});
	});

	form.addEventListener('submit', (event) => {
		const repositoryUrl = repositoryField.value.trim();
		const urlPattern = /^(https:\/\/github\.com\/)?[a-zA-Z0-9_.-]+\/[a-zA-Z0-9_.-]+$/;

		if (!repositoryUrl) {
			event.preventDefault();
			showMessage('Please enter a repository URL before saving.', 'error');
		} else if (!urlPattern.test(repositoryUrl)) {
			event.preventDefault();
			showMessage('Please enter a valid repository URL (owner/repo or GitHub URL).', 'error');
		}
	});

	tokenField.addEventListener('focus', () => {
		if (/^\*+$/.test(tokenField.value)) {
			tokenField.placeholder = 'Enter new token to replace existing one';
		}
	});

	tokenField.addEventListener('blur', () => {
		tokenField.placeholder = tokenPlaceholder;
	});
});
