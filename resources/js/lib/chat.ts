/**
 * POST a JSON body to a chat endpoint. Inertia's CSRF handling only covers
 * its own visits: the session's XSRF cookie rides the header manually.
 */
export function postChatJson<T>(url: string, body: unknown): Promise<T> {
    const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1];

    return fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : {}),
        },
        body: JSON.stringify(body),
    }).then((response): Promise<T> => (response.ok ? response.json() : Promise.reject(response.status)));
}

/** Display title of a conversation: the fallback for a null or empty title. */
export function displayThreadTitle(title: string | null, fallback: string): string {
    return title === null || title === '' ? fallback : title;
}
