import { usePage } from '@inertiajs/react';
import { ApiError, apiMessage } from '@/lib/api-client';

type SharedUploadLimits = {
    effectiveMb?: unknown;
};

export function useEffectiveUploadLimitMb(fallbackMb = 10) {
    const { uploadLimits } = usePage().props as {
        uploadLimits?: SharedUploadLimits;
    };
    const limit = Number(uploadLimits?.effectiveMb);

    return Number.isFinite(limit) && limit > 0 ? limit : fallbackMb;
}

export function uploadLimitBytes(limitMb: number) {
    return limitMb * 1024 * 1024;
}

export function uploadLimitLabel(limitMb: number) {
    return `${limitMb} MB`;
}

type AgencyImageLimits = {
    maxKiB: number;
    maxDimension: number;
    maxPixels: number;
};

export function useAgencyImageLimits() {
    const { agencyImageLimits } = usePage().props as {
        agencyImageLimits?: AgencyImageLimits;
    };

    return (
        agencyImageLimits ?? {
            maxKiB: 2048,
            maxDimension: 2048,
            maxPixels: 3_000_000,
        }
    );
}

export function agencyImageRequirements(limits: AgencyImageLimits) {
    return `JPEG, PNG, or WebP. Up to ${limits.maxKiB.toLocaleString()} KiB, ${limits.maxDimension.toLocaleString()} px per side, and ${limits.maxPixels.toLocaleString()} total pixels.`;
}

export function agencyImageSelectionError(
    file: File,
    limits: AgencyImageLimits,
) {
    if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
        return 'Select a JPEG, PNG, or WebP image.';
    }

    return file.size > limits.maxKiB * 1024
        ? `Select an image up to ${limits.maxKiB.toLocaleString()} KiB.`
        : null;
}

export function agencyImageUploadError(error: unknown) {
    if (error instanceof ApiError && error.status === 503) {
        return 'Image processing is temporarily unavailable. Try again later.';
    }

    return apiMessage(error, 'Unable to upload the image.');
}
