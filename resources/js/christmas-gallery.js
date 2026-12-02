export function registerChristmasGallery(Alpine) {
    Alpine.data('christmasGallery', (initial, endpoint) => ({
        items: initial.items,
        selected: null,
        returnFocus: null,
        timer: null,
        refreshing: false,
        onVisibility: null,
        previousOverflow: '',
        init() {
            this.onVisibility = () => {
                clearTimeout(this.timer);
                if (!document.hidden) this.refresh();
            };
            document.addEventListener('visibilitychange', this.onVisibility);
            this.schedule(initial.refresh_after_ms);
            // Correct a cached home page using server time, never the visitor's calendar.
            this.refresh();
        },
        schedule(delay) {
            clearTimeout(this.timer);
            if (!document.hidden) this.timer = setTimeout(() => this.refresh(), Math.min(delay, 2147483647));
        },
        async refresh() {
            if (this.refreshing) return;
            this.refreshing = true;
            try {
                const response = await fetch(endpoint, { cache: 'no-store', headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('Calendar unavailable');
                const snapshot = await response.json();
                this.items = snapshot.items;
                window.dispatchEvent(new CustomEvent('christmas-updated', { detail: snapshot }));
                this.schedule(snapshot.refresh_after_ms);
            } catch {
                // Keep the last verified state; do not reveal scheduled items on failure.
                this.schedule(60000);
            } finally {
                this.refreshing = false;
            }
        },
        scroll(direction) {
            this.$refs.strip.scrollBy({ left: direction * 360, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
        },
        show(item, trigger) {
            this.selected = item;
            this.returnFocus = trigger;
            if (typeof this.$refs.dialog.showModal !== 'function') {
                window.location.assign(item.url);
                return;
            }
            this.previousOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
            this.$refs.dialog.showModal();
            window.dispatchEvent(new CustomEvent('christmas-lightbox', { detail: { open: true } }));
        },
        close() { this.$refs.dialog.close(); },
        closed() {
            document.body.style.overflow = this.previousOverflow;
            this.returnFocus?.focus();
            this.selected = null;
            window.dispatchEvent(new CustomEvent('christmas-lightbox', { detail: { open: false } }));
        },
        step(direction) {
            if (!this.selected || this.items.length < 2) return;
            const index = this.items.findIndex(item => item.id === this.selected.id);
            this.selected = this.items[(index + direction + this.items.length) % this.items.length];
        },
        destroy() {
            clearTimeout(this.timer);
            document.removeEventListener('visibilitychange', this.onVisibility);
            if (this.$refs.dialog.open) this.closed();
        },
    }));
}
