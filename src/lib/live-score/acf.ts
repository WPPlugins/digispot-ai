/**
 * Best-effort read of ACF fields currently in the DOM. Shared by the
 * Gutenberg and Classic editor bundles (R11) — see Digispot_Preview_Source
 * §4.3.4 for the server side (allow-listed types, alt text resolved locally).
 */
export function collectAcfFields(): Array<{ name: string; type: string; value: unknown }> {
    const w = window as any;
    if (!w.acf || typeof w.acf.getFields !== 'function') return [];
    try {
        const fields = w.acf.getFields();
        const out: Array<{ name: string; type: string; value: unknown }> = [];
        const list = Array.isArray(fields) ? fields : Array.from(fields || []);
        list.forEach((f: any) => {
            try {
                out.push({ name: f.get('name'), type: f.get('type'), value: f.val() });
            } catch {
                /* one bad field must not drop the rest */
            }
        });
        return out;
    } catch {
        return [];
    }
}
