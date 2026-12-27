<script>
    (function () {
        if (window.__icardSessionKeepAliveBound) return;
        window.__icardSessionKeepAliveBound = true;

        const PING_INTERVAL_MS = 15 * 60 * 1000; // 15 minutes
        const WAKE_THRESHOLD_MS = 5 * 60 * 1000; // 5 minutes
        let lastPingAt = Date.now();
        let inflight = false;

        async function refreshSession(force = false) {
            if (inflight) return;
            if (!force && document.visibilityState === 'hidden') return;

            inflight = true;
            try {
                const response = await fetch('{{ route('session.keep-alive', [], false) }}', {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    cache: 'no-store',
                });

                if (response.ok) {
                    const data = await response.json();
                    if (data && data.token) {
                        const meta = document.querySelector('meta[name="csrf-token"]');
                        if (meta) {
                            meta.setAttribute('content', data.token);
                        }
                    }
                    lastPingAt = Date.now();
                }
            } catch (e) {
                // Ignore transient network errors while offline/sleeping
            } finally {
                inflight = false;
            }
        }

        setInterval(function () {
            refreshSession(false);
        }, PING_INTERVAL_MS);

        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible' && (Date.now() - lastPingAt) >= WAKE_THRESHOLD_MS) {
                refreshSession(true);
            }
        });

        window.addEventListener('online', function () {
            if ((Date.now() - lastPingAt) >= WAKE_THRESHOLD_MS) {
                refreshSession(true);
            }
        });

        document.addEventListener('livewire:init', function () {
            if (!window.Livewire || typeof window.Livewire.hook !== 'function') return;

            window.Livewire.hook('request', function ({ fail }) {
                fail(function ({ status, preventDefault }) {
                    if (status === 419) {
                        preventDefault();
                        window.location.reload();
                    }
                });
            });
        });
    })();
</script>
