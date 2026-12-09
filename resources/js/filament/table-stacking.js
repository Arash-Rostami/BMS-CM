(function () {
    const STORAGE_KEY = 'table_stacking';
    const STACKING_CLASSIC = 'classic';
    const STACKING_STACKED = 'stacked';
    const CLASS_CLASSIC = 'table-stacking-classic';
    const DEFAULT_RESET_KEY = 'table_stacking_cards_default';

    document.addEventListener('alpine:init', () => {
        if (window.__tableStackingBound) return;
        window.__tableStackingBound = true;

        const Alpine = window.Alpine;

        try {
            if (localStorage.getItem(DEFAULT_RESET_KEY) !== '1') {
                localStorage.setItem(STORAGE_KEY, STACKING_STACKED);
                localStorage.setItem(DEFAULT_RESET_KEY, '1');
            }
        } catch (e) {}

        Alpine.store('tableStackingClassic', localStorage.getItem(STORAGE_KEY) === STACKING_CLASSIC);

        const writeCookie = (classic) => {
            document.cookie = `${STORAGE_KEY}=${classic ? STACKING_CLASSIC : STACKING_STACKED};path=/;max-age=31536000;SameSite=Lax`;
        };

        writeCookie(Alpine.store('tableStackingClassic'));

        window.setTableStacking = (mode) => {
            const classic = mode === STACKING_CLASSIC;

            try {
                localStorage.setItem(STORAGE_KEY, classic ? STACKING_CLASSIC : STACKING_STACKED);
            } catch (e) {}

            writeCookie(classic);
            Alpine.store('tableStackingClassic', classic);
            window.Livewire?.dispatch('items-view-toggled');
        };

        const applyTableStacking = () => {
            document.documentElement.classList.toggle(CLASS_CLASSIC, Alpine.store('tableStackingClassic'));
        };

        Alpine.effect(applyTableStacking);
        document.addEventListener('livewire:navigated', applyTableStacking);
    });
})();
