export function registerChristmasGallery(Alpine) {
    Alpine.data('christmasGallery', (initial, endpoint) => ({
        items: initial.items,
        upcoming: initial.upcoming || [],
        selected: null,
        returnFocus: null,
        timer: null,
        refreshing: false,
        onVisibility: null,
        onWindowResize: null,
        onWindowScroll: null,
        previousOverflow: '',
        hasOverflow: false,
        previewItem: null,
        previewVisible: false,
        previewAnchor: null,
        previewX: 12,
        previewY: 12,
        previewHideTimer: null,
        previewClearTimer: null,
        init() {
            this.onVisibility = () => {
                clearTimeout(this.timer);
                if (!document.hidden) this.refresh();
            };
            this.onWindowResize = () => {
                this.updateOverflow();
                if (this.previewItem && this.previewAnchor) {
                    this.positionPreview(this.previewAnchor);
                }
            };
            this.onWindowScroll = () => {
                if (this.previewItem) this.hidePreview(true);
            };
            document.addEventListener('visibilitychange', this.onVisibility);
            window.addEventListener('resize', this.onWindowResize, { passive: true });
            window.addEventListener('scroll', this.onWindowScroll, { passive: true });
            this.$nextTick(() => this.updateOverflow());
            this.schedule(initial.refresh_after_ms);
            // Correct a cached home page using server time, never the visitor's calendar.
            this.refresh();
        },
        isSidebarMode() {
            return typeof window !== 'undefined'
                && typeof window.matchMedia === 'function'
                && window.matchMedia('(min-width: 1280px)').matches;
        },
        updateOverflow() {
            const strip = this.$refs.strip;
            if (!strip) {
                this.hasOverflow = false;
                return;
            }
            this.hasOverflow = this.isSidebarMode()
                ? (strip.scrollHeight > strip.clientHeight + 2)
                : (strip.scrollWidth > strip.clientWidth + 2);
        },
        canHoverPreview() {
            return typeof window !== 'undefined'
                && typeof window.matchMedia === 'function'
                && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
        },
        openPreview(item, anchor) {
            if (!this.canHoverPreview() || this.selected || (this.$refs.dialog && this.$refs.dialog.open)) {
                return;
            }
            this.cancelHidePreview();
            this.previewItem = item;
            this.previewAnchor = anchor;
            this.$nextTick(() => {
                this.positionPreview(anchor);
                requestAnimationFrame(() => {
                    if (this.previewItem && this.previewItem.id === item.id) {
                        this.previewVisible = true;
                    }
                });
            });
        },
        positionPreview(anchor) {
            if (!anchor) return;
            const rect = anchor.getBoundingClientRect();
            const margin = 12;
            const gap = 12;
            const popover = this.$refs.preview;
            const width = Math.min(popover?.offsetWidth || 340, window.innerWidth - margin * 2);
            const height = popover?.offsetHeight || 248;

            let x;
            let y;

            if (this.isSidebarMode()) {
                // En lateral izquierdo de escritorio, abrir hacia la derecha sin recortar ni tapar la miniatura
                x = rect.right + gap;
                if (x + width > window.innerWidth - margin) {
                    x = Math.max(margin, window.innerWidth - width - margin);
                }
                y = rect.top + (rect.height / 2) - (height / 2);
                y = Math.max(margin, Math.min(y, window.innerHeight - height - margin));
            } else {
                x = rect.left + (rect.width / 2) - (width / 2);
                x = Math.max(margin, Math.min(x, window.innerWidth - width - margin));

                y = rect.top - height - gap;
                if (y < margin) {
                    y = rect.bottom + gap;
                }
                if (y + height > window.innerHeight - margin) {
                    y = Math.max(margin, window.innerHeight - height - margin);
                }
            }

            this.previewX = Math.round(x);
            this.previewY = Math.round(y);
        },
        scheduleHidePreview() {
            clearTimeout(this.previewHideTimer);
            this.previewHideTimer = setTimeout(() => this.hidePreview(false), 140);
        },
        cancelHidePreview() {
            clearTimeout(this.previewHideTimer);
            clearTimeout(this.previewClearTimer);
        },
        hidePreview(immediate = false) {
            clearTimeout(this.previewHideTimer);
            clearTimeout(this.previewClearTimer);
            this.previewVisible = false;
            if (immediate || (typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches)) {
                this.previewItem = null;
                this.previewAnchor = null;
                return;
            }
            this.previewClearTimer = setTimeout(() => {
                if (!this.previewVisible) {
                    this.previewItem = null;
                    this.previewAnchor = null;
                }
            }, 190);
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
                this.upcoming = snapshot.upcoming || [];
                this.$nextTick(() => this.updateOverflow());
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
            this.hidePreview(true);
            const behavior = matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth';
            if (this.isSidebarMode()) {
                this.$refs.strip.scrollBy({ top: direction * 240, behavior });
            } else {
                this.$refs.strip.scrollBy({ left: direction * 360, behavior });
            }
        },
        show(item, trigger) {
            this.hidePreview(true);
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
            clearTimeout(this.previewHideTimer);
            clearTimeout(this.previewClearTimer);
            document.removeEventListener('visibilitychange', this.onVisibility);
            window.removeEventListener('resize', this.onWindowResize);
            window.removeEventListener('scroll', this.onWindowScroll);
            if (this.$refs.dialog.open) this.closed();
        },
    }));
}
