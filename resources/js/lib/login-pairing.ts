const key = 'mechero-login-pairing';

export function pairingFragment(hash: string | null = '') {
    return hash && /^#pair=[A-F0-9]{12}$/.test(hash) ? hash : '';
}

// Keep the public QR fragment in this tab across Fortify's redirects and MFA.
export function storeLoginPairing(fragment: string) {
    try {
        if (fragment) sessionStorage.setItem(key, fragment);
        else sessionStorage.removeItem(key);
    } catch {
        // Manual code entry remains available if storage is blocked.
    }
}

export function readLoginPairing() {
    if (typeof window === 'undefined') return '';
    if (location.hash) return pairingFragment(location.hash);
    try {
        return pairingFragment(sessionStorage.getItem(key));
    } catch {
        return '';
    }
}
