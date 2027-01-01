(() => {
	const panel = document.querySelector('[data-aperture-copy]');
	if (!panel) {
		return;
	}

	window.history.replaceState(null, '', panel.dataset.apertureCopy);
	window.addEventListener('pagehide', () => panel.remove(), { once: true });
	for (const button of panel.querySelectorAll('button')) {
		button.addEventListener('click', async () => {
			const input = button.parentElement.querySelector('input');
			try {
				await navigator.clipboard.writeText(input.value);
				button.textContent = button.dataset.copied;
			} catch {
				input.select();
			}
		});
	}
})();
