(() => {
	const fragment = window.location.hash;
	if (!fragment.startsWith('#access=')) {
		return;
	}

	window.history.replaceState(null, '', window.location.pathname);
	const key = fragment.slice(8);
	if (!/^[A-Za-z0-9_-]{43}$/.test(key)) {
		return;
	}

	const openSession = () => {
		const form = document.getElementById('ap-access');
		if (!form) {
			return;
		}
		const opening = document.getElementById('ap-opening');
		const field = document.getElementById('ap-key');
		field.value = key;
		form.hidden = true;
		opening.hidden = false;
		form.submit();
		field.value = '';
		window.addEventListener('pageshow', (event) => {
			if (event.persisted) {
				form.hidden = false;
				opening.hidden = true;
			}
		});
	};

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', openSession, { once: true });
	} else {
		openSession();
	}
})();
