@push('scripts')
    <script>
        (() => {
            const wrapper = document.querySelector('.app-content > .content-wrapper');
            const navs = Array.from(document.querySelectorAll('.header-navbar'));
            if (!wrapper || !navs.length || wrapper.querySelector('[data-sms-campaign-nav-offset]')) return;
            const spacer = document.createElement('div');
            spacer.setAttribute('data-sms-campaign-nav-offset', '');
            spacer.setAttribute('aria-hidden', 'true');
            spacer.style.height = '0px';
            wrapper.prepend(spacer);
            let frame = null;
            const measure = () => {
                frame = null;
                let bottom = 0;
                for (const nav of navs) {
                    const style = window.getComputedStyle(nav);
                    const rect = nav.getBoundingClientRect();
                    if (style.visibility !== 'hidden' && style.display !== 'none' && rect.width > 0 && rect.height > 0
                        && ['fixed', 'sticky', 'absolute'].includes(style.position)) bottom = Math.max(bottom, rect.bottom);
                }
                // Document top stays stable when the spacer or scroll position changes.
                const top = wrapper.getBoundingClientRect().top + window.scrollY;
                spacer.style.height = `${Math.max(0, Math.ceil(bottom + 16 - top))}px`;
            };
            const schedule = () => { if (frame === null) frame = window.requestAnimationFrame(measure); };
            const observer = typeof ResizeObserver === 'function' ? new ResizeObserver(schedule) : null;
            navs.forEach(nav => observer?.observe(nav));
            window.addEventListener('resize', schedule);
            window.addEventListener('load', schedule, {once: true});
            document.fonts?.ready.then(schedule);
            window.addEventListener('pagehide', () => {
                observer?.disconnect();
                window.removeEventListener('resize', schedule);
                if (frame !== null) window.cancelAnimationFrame(frame);
            }, {once: true});
            measure();
        })();
    </script>
@endpush
