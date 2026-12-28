{{-- Inline and before the stylesheet so the page never flashes the wrong theme. --}}
<script>
    (() => {
        const timezone = @js(\App\Support\Settings::timezone());
        const stored = () => {
            try {
                return localStorage.getItem('smartgate-theme');
            } catch {
                return null;
            }
        };
        let choice = stored() ?? 'auto';
        const hour = () => {
            try {
                return Number(new Intl.DateTimeFormat('en-GB', { timeZone: timezone, hour: '2-digit', hourCycle: 'h23' }).format(new Date()));
            } catch {
                return new Date().getHours();
            }
        };
        const apply = () => {
            const now = hour();
            const theme = ['day', 'night'].includes(choice) ? choice : (now >= 7 && now < 19 ? 'day' : 'night');
            document.documentElement.dataset.theme = theme;
            document.querySelectorAll('[data-theme-choice]').forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.themeChoice === choice)));
        };

        document.addEventListener('click', (event) => {
            const button = event.target.closest('[data-theme-choice]');
            if (!button) {
                return;
            }
            choice = button.dataset.themeChoice;
            try {
                localStorage.setItem('smartgate-theme', choice);
            } catch {}
            apply();
        });
        document.addEventListener('DOMContentLoaded', apply);
        document.addEventListener('livewire:navigated', apply);
        window.addEventListener('storage', () => {
            choice = stored() ?? 'auto';
            apply();
        });
        setInterval(apply, 60000);
        apply();
    })();
</script>
