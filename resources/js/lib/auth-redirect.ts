/**
 * Return target forwarded by a guest page (an invitation landing, say)
 * through the `redirect` query parameter. The login and register forms
 * post it back so the server can send the user where they came from.
 */
export function readRedirectTarget(url: string): string {
    return new URLSearchParams(url.split('?')[1] ?? '').get('redirect') ?? '';
}
