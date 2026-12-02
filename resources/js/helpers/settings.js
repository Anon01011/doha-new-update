/**
 * Convert persisted DB/JSON setting booleans ('1', '0', true, false, null) accurately.
 */
export function toSettingBool(value, fallback = false) {
    if (value === undefined || value === null || value === '') return fallback;
    if (typeof value === 'boolean') return value;
    if (value === 1 || value === '1' || value === 'true') return true;
    if (value === 0 || value === '0' || value === 'false') return false;
    return Boolean(value);
}
