// Keep HTML links clean for search engines while carrying ?shuffle=<seed|off> across interactive clicks,
// keyboard navigation (ArrowLeft/ArrowRight/Escape), and horizontal swipes.

function withShuffle(href) {
    const shuffle = document.body.dataset.shuffle;
    if (!shuffle) {
        return href;
    }
    const url = new URL(href, window.location.href);
    if (url.origin === window.location.origin && !url.searchParams.has('shuffle')) {
        url.searchParams.set('shuffle', shuffle);
    }
    return url.toString();
}

function follow(nav) {
    const link = document.querySelector(`a[data-nav="${nav}"]`);
    if (link) {
        window.location.href = withShuffle(link.href);
    }
}

document.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    const link = event.target.closest('a[data-shuffle-carry]');
    if (!link) {
        return;
    }
    const target = withShuffle(link.href);
    if (target !== link.href) {
        event.preventDefault();
        window.location.href = target;
    }
});

document.addEventListener('keydown', (event) => {
    if (event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) {
        return;
    }
    const nav = { ArrowLeft: 'prev', ArrowRight: 'next', Escape: 'back' }[event.key];
    if (nav) {
        follow(nav);
    }
});

let touchStart = null;

document.addEventListener('touchstart', (event) => {
    touchStart = { x: event.touches[0].clientX, y: event.touches[0].clientY };
}, { passive: true });

document.addEventListener('touchend', (event) => {
    if (!touchStart) {
        return;
    }
    const dx = event.changedTouches[0].clientX - touchStart.x;
    const dy = event.changedTouches[0].clientY - touchStart.y;
    touchStart = null;
    if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy)) {
        follow(dx < 0 ? 'next' : 'prev');
    }
}, { passive: true });
