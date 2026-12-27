/** Whether `version` is at least major.minor.patch; false for an unknown version ("" on Next 15 and 16.0/16.1). */
export function atLeast(version, major, minor, patch = 0) {
    const m = /^(\d+)\.(\d+)\.(\d+)/.exec(version);
    if (!m)
        return false;
    const have = [Number(m[1]), Number(m[2]), Number(m[3])];
    const want = [major, minor, patch];
    for (let i = 0; i < 3; i++) {
        if (have[i] !== want[i])
            return have[i] > want[i];
    }
    return true;
}
