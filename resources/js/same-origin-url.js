export function sameOriginUrl(value, currentLocation) {
    if (typeof value !== 'string' || !value.trim()) return null;

    try {
        const url = new URL(value, currentLocation);
        if ((url.protocol === 'https:' || url.protocol === 'http:')
            && url.origin === new URL(currentLocation).origin
            && !url.username && !url.password) {
            return url;
        }
    } catch {
        return null;
    }

    return null;
}
