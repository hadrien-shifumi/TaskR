/** Reads a scalar query param from the current Inertia URL. */
export function readParam(url: string, key: string): string {
    const query = url.split('?')[1] ?? '';
    return new URLSearchParams(query).get(key) ?? '';
}

/** The two filter params as a query object; empty values drop their param
 *  so filtered URLs stay clean and shareable. */
export function filterParams(actorFilter: string, typeFilter: string): Record<string, string> {
    const params: Record<string, string> = {};
    if (actorFilter !== '') {
        params.actor_id = actorFilter;
    }
    if (typeFilter !== '') {
        params.type = typeFilter;
    }
    return params;
}