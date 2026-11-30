// Hides operation status on an open page once it expires (FR-014). It fetches
// nothing: the page says how many seconds were left when it was built.
(() => {
    'use strict';

    const board = document.querySelector('[data-operation-expires-in]');
    if (!board) {
        return;
    }

    // One second short, because the number of seconds is rounded: hiding early
    // is safe, hiding late is not.
    const limit = (Number(board.dataset.operationExpiresIn) - 1) * 1000;
    const loadedAt = Date.now() - performance.now();
    let expired = false;
    let timer;

    // Time since the page was requested, never the device's time of day. The
    // monotonic clock may stop while the device sleeps, and the wall clock may
    // be set back, so the larger of the two is used.
    const elapsed = () => Math.max(performance.now(), Date.now() - loadedAt);

    const expire = () => {
        expired = true;
        board.querySelectorAll('[data-operation-value]').forEach((element) => {
            const fallback = element.dataset.operationFallback;
            if (fallback === undefined) {
                element.hidden = true;
            } else {
                element.textContent = fallback;
                // The only fallback of a status is the timetable's own label.
                element.className = 'status status--scheduled';
            }
        });
        // Sentences about the status that stay, with other wording.
        board.querySelectorAll('[data-operation-fallback]:not([data-operation-value])').forEach((element) => {
            element.textContent = element.dataset.operationFallback;
        });
        board.querySelectorAll('[data-operation-stale]').forEach((element) => {
            element.hidden = false;
        });
    };

    const check = () => {
        if (expired) {
            return;
        }
        clearTimeout(timer);
        const left = limit - elapsed();
        // Also when the attribute is not a number.
        if (!(left > 0)) {
            expire();
        } else {
            timer = setTimeout(check, left);
        }
    };

    // A timer may be late after the screen was off or the page was restored.
    document.addEventListener('visibilitychange', check);
    window.addEventListener('pageshow', check);
    check();
})();
