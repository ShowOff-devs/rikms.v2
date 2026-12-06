export function calculatePARPhysicalVariance(
    target: number | null,
    actual: number | null,
) {
    return target !== null && actual !== null
        ? Math.round((actual - target) * 10000) / 10000
        : null;
}

export function calculatePARUtilization(
    released: number | null,
    utilized: number | null,
) {
    return released !== null && released > 0 && utilized !== null
        ? Math.round((utilized / released) * 10000) / 100
        : null;
}
