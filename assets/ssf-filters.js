(function () {
	'use strict';

	const config = window.ssfConfig || {};
	const filtersContainer = document.getElementById('ssf-filters');

	if (!filtersContainer) return;

	const clearBtn = document.getElementById('ssf-clear-filters');
	const accordion = document.getElementById('ssf-accordion');

	const ACCORDION_BREAKPOINT = 768;

	const GRID_SELECTORS = [
		'.products',
		'.woo-products',
		'.woocommerce ul.products',
		'ul.products',
	];

	const PAGINATION_SELECTORS = [
		'.woocommerce-pagination',
		'nav.woocommerce-pagination',
		'.ssf-pagination',
	];

	let productGrid = null;
	let paginationContainer = null;
	let debounceTimer = null;
	let currentPage = 1;

	/* ------------------------------------------------------------------
	   Accordion (mobile/tablet)
	   ------------------------------------------------------------------ */

	function updateAccordionForViewport() {
		if (!accordion) return;

		const isDesktop = window.innerWidth > ACCORDION_BREAKPOINT;

		if (isDesktop) {
			accordion.open = true;
		} else {
			accordion.open = false;
		}
	}

	function initAccordion() {
		if (!accordion) return;

		updateAccordionForViewport();

		let resizeTimeout;
		window.addEventListener('resize', () => {
			clearTimeout(resizeTimeout);
			resizeTimeout = setTimeout(updateAccordionForViewport, 100);
		});

		// Prevent closing on desktop when user clicks the summary
		accordion.addEventListener('toggle', () => {
			if (window.innerWidth > ACCORDION_BREAKPOINT) {
				accordion.open = true;
			}
		});
	}

	/* ------------------------------------------------------------------
	   Expand / Collapse toggles
	   ------------------------------------------------------------------ */

	function initToggles() {
		filtersContainer.querySelectorAll('.ssf-filters__toggle').forEach((btn) => {
			btn.addEventListener('click', function () {
				const item = this.closest('.ssf-filters__item--parent');
				const childList = item ? item.querySelector('.ssf-filters__children') : null;
				if (!childList) return;

				const isExpanded = this.getAttribute('aria-expanded') === 'true';

				if (isExpanded) {
					childList.style.maxHeight = childList.scrollHeight + 'px';
					requestAnimationFrame(() => {
						childList.classList.add('ssf-filters__children--collapsed');
					});
					this.setAttribute('aria-expanded', 'false');
					this.textContent = '+';
				} else {
					childList.classList.remove('ssf-filters__children--collapsed');
					childList.style.maxHeight = childList.scrollHeight + 'px';
					childList.addEventListener('transitionend', function handler() {
						childList.style.maxHeight = '';
						childList.removeEventListener('transitionend', handler);
					});
					this.setAttribute('aria-expanded', 'true');
					this.textContent = '−';
				}
			});
		});

		// Set initial max-height so transitions work from expanded state
		filtersContainer.querySelectorAll('.ssf-filters__children').forEach((ul) => {
			if (!ul.classList.contains('ssf-filters__children--collapsed')) {
				ul.style.maxHeight = '';
			}
		});
	}

	/* ------------------------------------------------------------------
	   Helpers
	   ------------------------------------------------------------------ */

	function getCheckboxes() {
		return filtersContainer.querySelectorAll('.ssf-filter-checkbox');
	}

	function findProductGrid() {
		for (const sel of GRID_SELECTORS) {
			const el = document.querySelector(sel);
			if (el) return el;
		}
		return null;
	}

	function findPaginationContainer() {
		for (const sel of PAGINATION_SELECTORS) {
			const el = document.querySelector(sel);
			if (el) return el;
		}
		if (productGrid) {
			const div = document.createElement('div');
			div.className = 'ssf-pagination woocommerce-pagination';
			productGrid.parentNode.insertBefore(div, productGrid.nextSibling);
			return div;
		}
		return null;
	}

	function getSelectedCategories() {
		const selected = [];
		getCheckboxes().forEach((cb) => {
			if (cb.checked) {
				selected.push(cb.value);
			}
		});
		return selected;
	}

	function updateURL(categories) {
		const url = new URL(config.shopUrl || window.location.origin + window.location.pathname);

		if (categories.length > 0) {
			url.searchParams.set('_product_categories', categories.join(','));
		} else {
			url.searchParams.delete('_product_categories');
		}

		window.history.pushState({ ssfCategories: categories }, '', url.toString());
	}

	function toggleClearButton() {
		const hasActive = getSelectedCategories().length > 0;
		if (clearBtn) {
			clearBtn.style.display = hasActive ? 'inline' : 'none';
		}
	}

	function setLoading(isLoading) {
		if (!productGrid) return;

		if (isLoading) {
			productGrid.classList.add('ssf-loading');
			productGrid.setAttribute('aria-busy', 'true');
		} else {
			productGrid.classList.remove('ssf-loading');
			productGrid.setAttribute('aria-busy', 'false');
		}
	}

	/* ------------------------------------------------------------------
	   AJAX fetch
	   ------------------------------------------------------------------ */

	function fetchProducts(page) {
		if (!productGrid) {
			productGrid = findProductGrid();
		}
		if (!paginationContainer) {
			paginationContainer = findPaginationContainer();
		}
		if (!productGrid) {
			console.warn('SSF: Could not find product grid. Check GRID_SELECTORS.');
			return;
		}

		const categories = getSelectedCategories();
		currentPage = page || 1;

		setLoading(true);
		updateURL(categories);
		toggleClearButton();

		const formData = new FormData();
		formData.append('action', 'ssf_filter_products');
		formData.append('nonce', config.nonce);
		formData.append('categories', categories.join(','));
		formData.append('paged', currentPage);

		fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: formData,
		})
			.then((response) => {
				if (!response.ok) {
					throw new Error('Network response was not OK');
				}
				return response.json();
			})
			.then((result) => {
				if (result.success && result.data) {
					const wrapper = productGrid.parentElement;
					const tempDiv = document.createElement('div');
					tempDiv.innerHTML = result.data.html;

					const newGrid = tempDiv.querySelector('ul.products') || tempDiv.firstElementChild;

					if (newGrid) {
						wrapper.replaceChild(newGrid, productGrid);
						productGrid = newGrid;
					} else {
						productGrid.innerHTML = result.data.html;
					}

					if (paginationContainer) {
						paginationContainer.innerHTML = result.data.pagination || '';
						bindPaginationClicks();
					}

					productGrid.scrollIntoView({ behavior: 'smooth', block: 'start' });

					// Re-initialize OxyExtras infinite scroll (binding is lost when we replace the grid)
					reinitOxyExtrasInfiniteScroll();
				}
			})
			.catch((err) => {
				console.error('SSF filter error:', err);
			})
			.finally(() => {
				setLoading(false);
			});
	}

	function bindPaginationClicks() {
		if (!paginationContainer) return;

		paginationContainer.querySelectorAll('a.page-numbers').forEach((link) => {
			link.addEventListener('click', function (e) {
				e.preventDefault();
				const url = new URL(this.href);
				const page = url.searchParams.get('paged') || 1;
				fetchProducts(parseInt(page, 10));
			});
		});
	}

	/**
	 * Re-initialize OxyExtras infinite scroll after we replace the product grid.
	 * The grid replacement removes the Infinite Scroll binding; this restores it.
	 */
	function reinitOxyExtrasInfiniteScroll() {
		if (typeof window.jQuery === 'undefined' || typeof window.oxygen_init_infinitescroll !== 'function') {
			return;
		}
		// Small delay so DOM has settled
		requestAnimationFrame(() => {
			requestAnimationFrame(() => {
				window.oxygen_init_infinitescroll(window.jQuery);
			});
		});
	}

	/* ------------------------------------------------------------------
	   Event binding
	   ------------------------------------------------------------------ */

	function onFilterChange() {
		clearTimeout(debounceTimer);
		debounceTimer = setTimeout(() => {
			fetchProducts(1);
		}, 300);
	}

	// Use event delegation so checkboxes inside collapsed/expanded children work
	filtersContainer.addEventListener('change', function (e) {
		if (e.target.classList.contains('ssf-filter-checkbox')) {
			onFilterChange();
		}
	});

	if (clearBtn) {
		clearBtn.addEventListener('click', function (e) {
			e.preventDefault();
			getCheckboxes().forEach((cb) => {
				cb.checked = false;
			});
			fetchProducts(1);
		});
	}

	window.addEventListener('popstate', function (e) {
		const checkboxes = getCheckboxes();
		if (e.state && e.state.ssfCategories) {
			const cats = e.state.ssfCategories;
			checkboxes.forEach((cb) => {
				cb.checked = cats.includes(cb.value);
			});
			fetchProducts(1);
		} else {
			checkboxes.forEach((cb) => {
				cb.checked = false;
			});
			fetchProducts(1);
		}
	});

	/* ------------------------------------------------------------------
	   Init
	   ------------------------------------------------------------------ */

	initAccordion();
	initToggles();
})();
