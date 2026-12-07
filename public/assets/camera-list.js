(() => {
    const ids = document.currentScript.dataset.servers.split(',').filter(Boolean);
    const results = document.getElementById('camera-table-results');
    const warning = document.getElementById('camera-refresh-warning');
    const tableUrl = '/admin/cameras/table' + location.search;
    const controller = new AbortController();
    const options = {signal: controller.signal, cache: 'no-store', redirect: 'error'};
    let rendering = false, pending = false;

    // Serialize local snapshots: a late response must not undo a newer DVR observation.
    async function redraw() {
        pending = true;
        if (rendering) return;
        rendering = true;
        try {
            while (pending && !controller.signal.aborted) {
                pending = false;
                const response = await fetch(tableUrl, options);
                if (!response.ok) throw new Error();
                const html = await response.text();
                const scroll = results.querySelector('.table-wrap').scrollLeft;
                results.innerHTML = html;
                results.querySelector('.table-wrap').scrollLeft = scroll;
            }
        } catch {
            if (!controller.signal.aborted) warning.hidden = false;
        } finally {
            rendering = false;
        }
    }

    async function worker() {
        while (ids.length && !controller.signal.aborted) {
            const id = ids.shift();
            try {
                for (let attempt = 0; ; attempt++) {
                    const response = await fetch('/admin/cameras/refresh', {
                        ...options, method: 'POST', body: new URLSearchParams({server_id: id, csrf: window.SESAME_CSRF})
                    });
                    if (response.status === 202 && attempt < 4) {
                        // Another tab is already waiting for this DVR.
                        await new Promise(resolve => setTimeout(resolve, 2000));
                        continue;
                    }
                    if (!response.ok || !(await response.json()).ok) warning.hidden = false;
                    break;
                }
                await redraw();
            } catch {
                if (!controller.signal.aborted) warning.hidden = false;
            }
        }
    }

    window.addEventListener('pagehide', event => {
        if (!event.persisted) controller.abort();
    }, {once: true});
    requestAnimationFrame(() => setTimeout(() => {
        const workers = Math.min(3, ids.length);
        for (let i = 0; i < workers; i++) worker();
    }, 0));
})();
