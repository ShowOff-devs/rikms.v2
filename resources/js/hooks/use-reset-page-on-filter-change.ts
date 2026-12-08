import { useState } from 'react';

/** Reset pagination during render so a new filter never requests the old page. */
export function useResetPageOnFilterChange(
    setPage: (page: number) => void,
    filters: readonly unknown[],
): void {
    useResetOnInputsChange(filters, () => setPage(1));
}

/** Reset local state during the render that observes changed request inputs. */
export function useResetOnInputsChange(
    filters: readonly unknown[],
    reset: () => void,
): void {
    const [previousFilters, setPreviousFilters] = useState(filters);

    if (
        filters.some(
            (filter, index) => !Object.is(filter, previousFilters[index]),
        )
    ) {
        setPreviousFilters(filters);
        reset();
    }
}
