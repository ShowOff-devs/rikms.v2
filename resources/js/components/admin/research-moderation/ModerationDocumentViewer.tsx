import { ChevronLeft, ChevronRight, Minus, Plus } from 'lucide-react';
import type {
    PDFDocumentLoadingTask,
    PDFDocumentProxy,
    RenderTask,
} from 'pdfjs-dist';
import workerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?url';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';

export function ModerationDocumentViewer({
    url,
    fileName,
    onPageViewed,
}: {
    url: string;
    fileName: string;
    onPageViewed: () => void;
}) {
    const [pdf, setPdf] = useState<PDFDocumentProxy | null>(null);
    const [pageNumber, setPageNumber] = useState(1);
    const [zoom, setZoom] = useState(100);
    const [width, setWidth] = useState(0);
    const [retry, setRetry] = useState(0);
    const [error, setError] = useState<string | null>(null);
    const [rendering, setRendering] = useState(true);
    const containerRef = useRef<HTMLDivElement>(null);
    const canvasRef = useRef<HTMLCanvasElement>(null);

    useEffect(() => {
        let cancelled = false;
        let loadingTask: PDFDocumentLoadingTask | undefined;

        void import('pdfjs-dist')
            .then(async ({ getDocument, GlobalWorkerOptions }) => {
                if (cancelled) {
                    return;
                }

                GlobalWorkerOptions.workerSrc = workerUrl;
                loadingTask = getDocument({
                    url,
                    enableXfa: false,
                    useWasm: false,
                    stopAtErrors: true,
                });
                const document = await loadingTask.promise;

                if (!cancelled) {
                    setPdf(document);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setError('The PDF preview could not open this document.');
                }
            });

        return () => {
            cancelled = true;
            void loadingTask?.destroy().catch(() => {});
        };
    }, [url, retry]);

    useEffect(() => {
        const container = containerRef.current;

        if (!container) {
            return;
        }

        const observer = new ResizeObserver(([entry]) =>
            setWidth(Math.floor(entry.contentRect.width)),
        );
        observer.observe(container);

        return () => observer.disconnect();
    }, []);

    useEffect(() => {
        const canvas = canvasRef.current;

        if (!pdf || !canvas || !width) {
            return;
        }

        let cancelled = false;
        let renderTask: RenderTask | undefined;
        setRendering(true);

        void pdf
            .getPage(pageNumber)
            .then(async (page) => {
                if (cancelled) {
                    return;
                }

                const natural = page.getViewport({ scale: 1 });
                const displayWidth = (width * zoom) / 100;
                const viewport = page.getViewport({
                    scale: displayWidth / natural.width,
                });
                // Bound the bitmap size even when a PDF has an unusual aspect ratio.
                const density = Math.min(
                    window.devicePixelRatio || 1,
                    2,
                    4096 / Math.max(viewport.width, viewport.height),
                );
                canvas.width = Math.max(
                    1,
                    Math.floor(viewport.width * density),
                );
                canvas.height = Math.max(
                    1,
                    Math.floor(viewport.height * density),
                );
                canvas.style.width = `${Math.round(viewport.width)}px`;
                renderTask = page.render({
                    canvas,
                    viewport,
                    transform: [density, 0, 0, density, 0, 0],
                });
                await renderTask.promise;

                if (!cancelled) {
                    setRendering(false);
                    onPageViewed();
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setError('This PDF page could not be rendered.');
                    setRendering(false);
                }
            });

        return () => {
            cancelled = true;
            renderTask?.cancel();
        };
    }, [pdf, pageNumber, width, zoom, onPageViewed]);

    function retryPreview() {
        setError(null);
        setRendering(true);
        setPdf(null);
        setPageNumber(1);
        setRetry((attempt) => attempt + 1);
    }

    return (
        <div
            aria-label="PDF preview"
            className="mt-3 overflow-hidden rounded-lg border border-slate-200 bg-white"
        >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 p-2">
                <div
                    className="flex items-center gap-1"
                    role="group"
                    aria-label="Page navigation"
                >
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label="Previous page"
                        disabled={!pdf || pageNumber === 1 || Boolean(error)}
                        onClick={() => setPageNumber(pageNumber - 1)}
                    >
                        <ChevronLeft aria-hidden="true" />
                    </Button>
                    <span
                        aria-live="polite"
                        className="px-1 text-xs tabular-nums"
                    >
                        {pdf
                            ? `Page ${pageNumber} of ${pdf.numPages}`
                            : 'PDF preview'}
                    </span>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label="Next page"
                        disabled={
                            !pdf ||
                            pageNumber === pdf.numPages ||
                            Boolean(error)
                        }
                        onClick={() => setPageNumber(pageNumber + 1)}
                    >
                        <ChevronRight aria-hidden="true" />
                    </Button>
                </div>
                <div
                    className="flex items-center gap-1"
                    role="group"
                    aria-label="PDF zoom"
                >
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label="Zoom out"
                        disabled={!pdf || zoom === 50 || Boolean(error)}
                        onClick={() => setZoom(zoom - 25)}
                    >
                        <Minus aria-hidden="true" />
                    </Button>
                    <span className="min-w-12 text-center text-xs tabular-nums">
                        {zoom === 100 ? 'Fit width' : `${zoom}%`}
                    </span>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label="Zoom in"
                        disabled={!pdf || zoom === 200 || Boolean(error)}
                        onClick={() => setZoom(zoom + 25)}
                    >
                        <Plus aria-hidden="true" />
                    </Button>
                </div>
            </div>
            {error ? (
                <div className="p-4 text-sm">
                    <p role="alert" className="mb-2 text-red-700">
                        {error} You can also open the PDF in a new tab.
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={retryPreview}
                    >
                        Retry preview
                    </Button>
                </div>
            ) : rendering ? (
                <p role="status" className="p-3 text-xs">
                    Loading PDF page…
                </p>
            ) : null}
            <div
                ref={containerRef}
                className="max-h-[55dvh] overflow-auto bg-slate-100 [scrollbar-gutter:stable]"
                tabIndex={0}
                aria-label="PDF page scroll area"
                aria-busy={!error && rendering}
            >
                <canvas
                    ref={canvasRef}
                    role="img"
                    aria-label={`Page ${pageNumber} of ${fileName}`}
                    className={`mx-auto max-w-none bg-white ${rendering ? 'invisible' : ''}`}
                    hidden={Boolean(error)}
                />
            </div>
        </div>
    );
}
