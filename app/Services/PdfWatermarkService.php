<?php

namespace App\Services;

use App\Exceptions\PdfPasswordRequiredException;
use App\Models\ResearchFile;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Smalot\PdfParser\Parser;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Process;
use Throwable;

class PdfWatermarkService
{
    private const WATERMARK = 'Downloaded from RIKMS';

    /**
     * @param  list<string>  $details
     * @param  array<string, string>  $headers
     */
    public function download(ResearchFile $file, array $details = [], array $headers = []): StreamedResponse
    {
        $source = null;
        try {
            $source = Storage::disk($file->disk)->readStream($file->path);
            if (! is_resource($source)) {
                throw new RuntimeException('Unable to read the original PDF.');
            }

            $output = $this->stamp($source, $details, $file->id);

            return response()->streamDownload(static function () use ($output): void {
                try {
                    readfile($output->path);
                } finally {
                    $output->delete();
                }
            }, $file->original_name, $headers + ['Content-Type' => 'application/pdf']);
        } catch (PdfPasswordRequiredException) {
            Log::notice('Research PDF requires an opening password.', ['file_id' => $file->id, 'qpdf_exit_code' => 2]);

            abort(422, 'This PDF requires a password. Please contact the agency for a copy that can be downloaded.', $headers);
        } catch (Throwable $exception) {
            $this->logFailure($exception, $file->id);

            abort(503, 'The watermarked PDF is temporarily unavailable.', $headers);
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
        }
    }

    public function ready(bool $roundTrip): bool
    {
        try {
            if (! $roundTrip) {
                return $this->runQpdf(['--version'], 5) === 0;
            }

            $pdf = new Dompdf;
            $pdf->loadHtml('<p>RIKMS PDF readiness probe</p>');
            $pdf->render();
            $stamped = $this->stamp($pdf->output(), []);
            $pages = (new Parser)->parseFile($stamped->path)->getPages();

            return count($pages) === 1
                && str_contains($pages[0]->getText(), 'RIKMS PDF readiness probe')
                && str_contains($pages[0]->getText(), self::WATERMARK);
        } catch (Throwable $exception) {
            $this->logFailure($exception);

            return false;
        }
    }

    /** @param list<string> $details */
    private function stamp(mixed $source, array $details, ?int $fileId = null): PdfWatermarkTemporaryFile
    {
        $input = PdfWatermarkTemporaryFile::create();
        $overlay = PdfWatermarkTemporaryFile::create();
        $output = PdfWatermarkTemporaryFile::create();
        $watermark = $this->overlay($details);

        if (! file_put_contents($input->path, $source)
            || file_put_contents($overlay->path, $watermark) !== strlen($watermark)) {
            throw new RuntimeException('Unable to prepare the PDF watermark files.');
        }

        $exitCode = $this->runQpdf([$input->path, '--overlay', $overlay->path, '--from=', '--repeat=1', '--', $output->path], 20);

        if ($exitCode === 2 && $this->runQpdf(['--requires-password', $input->path], 5) === 0) {
            throw new PdfPasswordRequiredException;
        }

        if (! in_array($exitCode, [0, 3], true)) {
            throw new RuntimeException('QPDF could not apply the watermark.', $exitCode);
        }

        if ($exitCode === 3) {
            $checkCode = $this->runQpdf(['--check', $output->path], 10);
            if ($checkCode !== 0) {
                throw new RuntimeException('The recovered watermarked PDF failed validation.', $checkCode);
            }

            Log::notice('Recovered PDF watermarked and checked.', ['file_id' => $fileId, 'qpdf_exit_code' => $exitCode]);
        }

        if (file_get_contents($output->path, length: 5) !== '%PDF-') {
            throw new RuntimeException('Watermarked PDF is missing.');
        }

        return $output;
    }

    /** @param list<string> $arguments */
    private function runQpdf(array $arguments, int $timeout): int
    {
        $binary = str_replace('/', DIRECTORY_SEPARATOR, config('pdf.qpdf_binary'));
        $process = new Process([$binary, ...$arguments], timeout: $timeout);
        $process->disableOutput();

        return $process->run();
    }

    private function logFailure(Throwable $exception, ?int $fileId = null): void
    {
        Log::warning('Could not watermark research PDF.', [
            'file_id' => $fileId,
            'exception' => $exception::class,
            'error_code' => $exception->getCode(),
        ]);
    }

    /** @param list<string> $details */
    private function overlay(array $details): string
    {
        $pdf = new Dompdf;
        $pdf->setPaper([0, 0, 500, 500]);
        $pdf->loadHtml('<html><body></body></html>');
        $pdf->render();

        $canvas = $pdf->getCanvas();
        $fonts = $pdf->getFontMetrics();
        $font = $fonts->getFont('Helvetica', 'bold');
        $canvas->rotate(-28, 250, 250);
        $canvas->set_opacity(0.33);

        $lines = [self::WATERMARK, ...$details];
        $top = 250 - (count($lines) * 20 + 10) / 2;

        foreach ($lines as $index => $line) {
            $size = $index === 0 ? 27 : 14;
            $width = $fonts->getTextWidth($line, $font, $size);
            if ($width > 415) {
                $size *= 415 / $width;
                $width = 415;
            }

            $canvas->text((500 - $width) / 2, $top, $line, $font, $size, [0.23, 0.29, 0.36]);
            $top += $index === 0 ? 34 : 20;
        }

        return $pdf->output();
    }
}
