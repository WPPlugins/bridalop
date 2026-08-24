/**
 * Talks to our own WordPress REST routes, never to BridalOp directly.
 *
 * The BridalOp bearer token deliberately isn't available here — PHP holds it
 * and proxies. Anything in this bundle is readable by every other script on
 * the admin page, which is exactly the wrong place for it.
 */
const cfg = window.bridalopAdmin || {};

async function request(path, options = {}) {
    const response = await fetch(`${cfg.restUrl}${path}`, {
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': cfg.nonce,
        },
        ...options,
    });

    const body = await response.json().catch(() => null);

    if (!response.ok) {
        const error = new Error(body?.message || `Request failed (HTTP ${response.status}).`);
        error.code = body?.code;
        error.status = response.status;
        throw error;
    }

    // WordPress hands WP_Errors back with a `code`/`message` shape. Treat one
    // that slips through with a 200 as the failure it is, rather than letting
    // the UI render it as data.
    if (body && body.code && body.message && !body.connection) {
        const error = new Error(body.message);
        error.code = body.code;
        throw error;
    }

    return body;
}

export const api = {
    state: () => request('/state'),
    status: () => request('/status'),
};

export const config = cfg;
