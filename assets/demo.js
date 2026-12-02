(() => {
	const demo = document.querySelector('[data-sg-demo]');
	if (!demo) {
		return;
	}

	const preview = demo.querySelector('[data-sg-preview]');
	const fault = demo.querySelector('[data-sg-fault]');
	const success = demo.querySelector('[data-sg-fixed]');
	const repair = demo.querySelector('[data-sg-repair]');
	const reset = demo.querySelector('[data-sg-reset]');

	const setRecovered = (recovered) => {
		preview.classList.toggle('sg-preserved-css', recovered);
		fault.hidden = recovered;
		success.hidden = !recovered;
		repair.disabled = recovered;
		reset.disabled = !recovered;
	};

	repair.addEventListener('click', () => {
		setRecovered(true);
		reset.focus();
	});

	reset.addEventListener('click', () => {
		setRecovered(false);
		repair.focus();
	});

	setRecovered(false);
})();
